<?php

declare(strict_types=1);

namespace Kintai\Bundles\ShiftClaim\Tests;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Les migrations créent les tables du bundle, préfixées par le slug, avec une seule ligne par demande. */
final class MigrationTest extends TestCase
{
    public function test_les_tables_ont_les_colonnes_attendues(): void
    {
        $this->assertEqualsCanonicalizing(
            ['id', 'store_id', 'date_locale', 'heure_debut', 'heure_fin', 'debut_utc', 'fin_utc', 'shift_type_id', 'pause_minutes', 'notes', 'statut',
                'shift_id', 'titulaire_id', 'attribue_a', 'publie_par', 'clos_le', 'created_at', 'updated_at'],
            Schema::getColumnListing('shift_claim_ouverts'),
        );
        $this->assertEqualsCanonicalizing(
            ['demande_id', 'ouvert_id', 'demandeur_id', 'store_id', 'statut'],
            Schema::getColumnListing('shift_claim_candidatures'),
        );
    }

    public function test_les_fichiers_de_migration_sont_prefixes_par_le_slug(): void
    {
        $fichiers = glob(__DIR__.'/../database/migrations/*.php') ?: [];
        $this->assertNotEmpty($fichiers);

        foreach ($fichiers as $fichier) {
            $this->assertMatchesRegularExpression('/^\d{4}_\d{2}_\d{2}_\d{6}_shift_claim_/', basename($fichier));
        }
    }

    public function test_une_demande_n_a_qu_une_candidature(): void
    {
        $ligne = ['demande_id' => 1, 'ouvert_id' => 1, 'demandeur_id' => 1, 'store_id' => 1, 'statut' => 'en_attente'];
        DB::table('shift_claim_candidatures')->insert($ligne);

        $this->expectException(QueryException::class);
        DB::table('shift_claim_candidatures')->insert($ligne);
    }

    public function test_le_statut_d_un_ouvert_est_ouvert_par_defaut(): void
    {
        $id = DB::table('shift_claim_ouverts')->insertGetId([
            'store_id' => 1, 'date_locale' => '2099-01-01', 'heure_debut' => '09:00', 'heure_fin' => '10:00',
            'debut_utc' => '2099-01-01 09:00:00', 'fin_utc' => '2099-01-01 10:00:00', 'publie_par' => 1,
        ]);

        $this->assertSame('ouvert', DB::table('shift_claim_ouverts')->where('id', $id)->value('statut'));
    }

    public function test_le_retour_arriere_supprime_les_tables(): void
    {
        (require __DIR__.'/../database/migrations/2026_12_05_000100_shift_claim_create_tables.php')->down();

        $this->assertFalse(Schema::hasTable('shift_claim_ouverts'));
        $this->assertFalse(Schema::hasTable('shift_claim_candidatures'));
    }
}
