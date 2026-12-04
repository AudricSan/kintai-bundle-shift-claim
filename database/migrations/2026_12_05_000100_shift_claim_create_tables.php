<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tables du bundle « shifts ouverts », dans la base de chaque organisation où il est activé :
 *  - shift_claim_ouverts : un shift ouvert. Le noyau n'a pas de shift sans titulaire (`shifts.user_id` n'est pas nul) :
 *    le créneau vit ici, et le vrai shift est créé (ou réassigné) à l'approbation d'une candidature, par le service
 *    d'écriture du noyau. `shift_id` + `titulaire_id` renseignés = shift existant mis à disposition (cédé) ;
 *    `statut` : ouvert, pourvu, retire.
 *  - shift_claim_candidatures : une ligne par candidature (demande du moteur), tenue à jour par `apresChangement`.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('shift_claim_ouverts', function (Blueprint $table) {
            $table->id();
            // Pas de clés étrangères : les tables du noyau ne sont pas la propriété du bundle.
            $table->unsignedBigInteger('store_id');
            // Horaires locaux du magasin (jour du début, H:i ; fin avant début = le lendemain) et instants UTC correspondants.
            $table->date('date_locale');
            $table->string('heure_debut', 5);
            $table->string('heure_fin', 5);
            $table->dateTime('debut_utc');
            $table->dateTime('fin_utc');
            $table->unsignedBigInteger('shift_type_id')->nullable();
            $table->unsignedSmallInteger('pause_minutes')->nullable();
            $table->text('notes')->nullable();
            $table->string('statut', 10)->default('ouvert');
            // Shift cédé : le shift existant et son titulaire au moment de la publication.
            $table->unsignedBigInteger('shift_id')->nullable();
            $table->unsignedBigInteger('titulaire_id')->nullable();
            // Résultat : employé retenu (pourvu) ; `shift_id` est alors le shift attribué.
            $table->unsignedBigInteger('attribue_a')->nullable();
            $table->unsignedBigInteger('publie_par');
            $table->dateTime('clos_le')->nullable();
            $table->timestamps();

            $table->index(['store_id', 'statut', 'debut_utc']);
            $table->index('shift_id');
        });

        Schema::create('shift_claim_candidatures', function (Blueprint $table) {
            // Identifiant de la demande du noyau : pas de clé étrangère.
            $table->unsignedBigInteger('demande_id')->unique();
            $table->unsignedBigInteger('ouvert_id');
            $table->unsignedBigInteger('demandeur_id');
            $table->unsignedBigInteger('store_id');
            // Statut de la demande du moteur (brouillon, en_attente, approuvee, refusee, annulee).
            $table->string('statut', 30);

            $table->index(['ouvert_id', 'statut']);
            $table->index(['demandeur_id', 'statut']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('shift_claim_candidatures');
        Schema::dropIfExists('shift_claim_ouverts');
    }
};
