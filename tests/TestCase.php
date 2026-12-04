<?php

declare(strict_types=1);

namespace Kintai\Bundles\ShiftClaim\Tests;

use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\DatabaseTransactionsManager;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Events\Dispatcher;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Schema;
use Illuminate\Translation\FileLoader;
use Illuminate\Translation\Translator;
use Illuminate\Validation\Factory as ValidationFactory;
use Kintai\Contract\Evenements\ShiftOuvertClos;
use Kintai\Contract\Notifications\Notificateur;
use Kintai\Contract\Shifts\EcritureShifts;
use PHPUnit\Framework\TestCase as BaseTestCase;

/**
 * Mini-conteneur Illuminate : traducteur (langues du bundle), répartiteur d'événements et base SQLite en mémoire avec
 * les migrations du bundle, plus les tables du noyau que le bundle lit (`shifts`, `users`, `stores`, `store_user`,
 * `demande_evenements`, `role_assignments`, `role_permissions`), reproduites avec leurs colonnes réelles.
 * L'intégration complète (moteur, activation par organisation, journal) est vérifiée par un test d'activation dans l'application.
 */
abstract class TestCase extends BaseTestCase
{
    protected Capsule $capsule;

    /** @var list<ShiftOuvertClos> événements `ShiftOuvertClos` émis pendant le test */
    protected array $evenements = [];

    protected FausseEcritureShifts $ecriture;

    protected FauxNotificateur $notificateur;

    protected function setUp(): void
    {
        parent::setUp();

        $conteneur = new Container;
        Container::setInstance($conteneur);

        $chargeur = new FileLoader(new Filesystem, dirname(__DIR__).'/lang');
        $chargeur->addJsonPath(dirname(__DIR__).'/lang');
        $conteneur->instance('translator', new Translator($chargeur, 'fr'));
        $conteneur->instance('validator', new ValidationFactory($conteneur->make('translator'), $conteneur));

        $this->capsule = new Capsule($conteneur);
        $this->capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
        $this->capsule->setAsGlobal();
        $conteneur->instance('db', $this->capsule->getDatabaseManager());
        // Sans gestionnaire de transactions, `DB::afterCommit` (émission des événements après validation) lèverait une erreur.
        $conteneur->instance('db.transactions', new DatabaseTransactionsManager);
        $conteneur->instance('db.schema', $this->capsule->getConnection()->getSchemaBuilder());

        $this->evenements = [];
        $evenements = new Dispatcher($conteneur);
        $evenements->listen(ShiftOuvertClos::class, function (ShiftOuvertClos $evenement): void {
            $this->evenements[] = $evenement;
        });
        $conteneur->instance('events', $evenements);

        $this->ecriture = new FausseEcritureShifts;
        $this->notificateur = new FauxNotificateur;
        $conteneur->instance(EcritureShifts::class, $this->ecriture);
        $conteneur->instance(Notificateur::class, $this->notificateur);

        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($conteneur);

        $this->tablesDuNoyau();

        foreach (glob(dirname(__DIR__).'/database/migrations/*.php') ?: [] as $migration) {
            (require $migration)->up();
        }
    }

    protected function tearDown(): void
    {
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication(null);
        Container::setInstance(null);

        parent::tearDown();
    }

    protected function langue(string $code): void
    {
        Container::getInstance()->make('translator')->setLocale($code);
    }

    /** Colonnes du noyau (database/migrations/tenant) utiles au bundle. */
    private function tablesDuNoyau(): void
    {
        Schema::create('shifts', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('store_id');
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('shift_type_id')->nullable();
            $table->dateTime('debut_utc');
            $table->dateTime('fin_utc');
            $table->date('date_locale');
            $table->unsignedSmallInteger('pause_minutes')->default(0);
            $table->unsignedInteger('duree_minutes');
            $table->text('notes')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('nom');
        });

        Schema::create('stores', function (Blueprint $table) {
            $table->id();
            $table->string('nom');
            $table->string('fuseau', 64);
        });

        Schema::create('store_user', function (Blueprint $table) {
            $table->unsignedBigInteger('store_id');
            $table->unsignedBigInteger('user_id');
            $table->boolean('actif')->default(true);
        });

        // Historique des demandes : le moteur y écrit chaque changement (acteur compris) avant d'appeler le hook du type.
        Schema::create('demande_evenements', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('demande_id');
            $table->unsignedBigInteger('acteur_id')->nullable();
            $table->string('de_statut', 20)->nullable();
            $table->string('vers_statut', 20);
        });

        Schema::create('role_assignments', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('role_id');
            $table->unsignedBigInteger('store_id')->nullable();
        });

        Schema::create('role_permissions', function (Blueprint $table) {
            $table->unsignedBigInteger('role_id');
            $table->string('cle');
        });

        // Magasin 1 et 2, fuseau UTC : les horaires locaux des tests sont des instants UTC.
        DB::table('stores')->insert([['id' => 1, 'nom' => 'Magasin 1', 'fuseau' => 'UTC'], ['id' => 2, 'nom' => 'Magasin 2', 'fuseau' => 'UTC']]);
    }

    protected function affecter(int $userId, int $storeId, bool $actif = true): void
    {
        DB::table('store_user')->insert(['store_id' => $storeId, 'user_id' => $userId, 'actif' => $actif]);
    }

    /** Donne une permission à l'utilisateur, sur un magasin (rôle limité) ou globalement (null). */
    protected function donner(int $userId, string $cle, ?int $storeId): void
    {
        $roleId = (int) DB::table('role_assignments')->max('id') + 1;
        DB::table('role_assignments')->insert(['user_id' => $userId, 'role_id' => $roleId, 'store_id' => $storeId]);
        DB::table('role_permissions')->insert(['role_id' => $roleId, 'cle' => $cle]);
    }

    /** Crée un shift de 09h à 17h le jour donné et renvoie son identifiant. */
    protected function shift(int $userId, int $storeId, string $date): int
    {
        return (int) DB::table('shifts')->insertGetId([
            'store_id' => $storeId,
            'user_id' => $userId,
            'debut_utc' => $date.' 09:00:00',
            'fin_utc' => $date.' 17:00:00',
            'date_locale' => $date,
            'duree_minutes' => 480,
        ]);
    }

    /** Ce que fait le moteur avant le hook : trace le changement avec son acteur. */
    protected function tracer(int $demandeId, int $acteurId, string $vers): void
    {
        DB::table('demande_evenements')->insert(['demande_id' => $demandeId, 'acteur_id' => $acteurId, 'vers_statut' => $vers]);
    }

    /**
     * Insère un shift ouvert (créneau libre par défaut) et renvoie son identifiant.
     *
     * @param  array<string, mixed>  $surcharge
     */
    protected function ouvert(array $surcharge = []): int
    {
        return (int) DB::table('shift_claim_ouverts')->insertGetId([
            'store_id' => 1,
            'date_locale' => '2099-06-10',
            'heure_debut' => '09:00',
            'heure_fin' => '17:00',
            'debut_utc' => '2099-06-10 09:00:00',
            'fin_utc' => '2099-06-10 17:00:00',
            'statut' => 'ouvert',
            'publie_par' => 99,
            ...$surcharge,
        ]);
    }

    protected function proprietaire(int $shiftId): int
    {
        return (int) DB::table('shifts')->where('id', $shiftId)->value('user_id');
    }
}
