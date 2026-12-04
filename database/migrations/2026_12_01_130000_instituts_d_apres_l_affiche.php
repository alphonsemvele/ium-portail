<?php

use App\Support\InstitutsAffiche;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Rattache chaque département à son institut d'après l'affiche
 * « Nos instituts & filières » : ses filières et ses spécialités disent
 * de quel institut il relève, et l'institut coiffe ensuite tout ce qui
 * est en dessous.
 *
 * Remplace le premier rattachement, fait sur le seul nom du département.
 * Le résultat s'imprime dans le journal de déploiement.
 */
return new class extends Migration
{
    public function up(): void
    {
        $ids = [];
        foreach (InstitutsAffiche::INSTITUTS as $sigle => [$fr, $en]) {
            $ids[$sigle] = DB::table('sections')->where('code', $sigle)->value('id')
                ?? DB::table('sections')->insertGetId([
                    'name' => $fr, 'name_en' => $en, 'abbreviation' => $sigle, 'code' => $sigle,
                    'status' => 'Success', 'created_at' => now(), 'updated_at' => now(),
                ]);
        }

        echo "\n";

        DB::table('departements')->where('status', '!=', 'failed')->orderBy('id')
            ->get(['id', 'nom', 'section_id'])
            ->each(function ($departement) use ($ids) {
                $filieres = DB::table('filieres')->where('departement_id', $departement->id)
                    ->where('status', '!=', 'failed')->get(['id', 'name']);
                $specialites = DB::table('specialites')->whereIn('filiere_id', $filieres->pluck('id'))
                    ->where('status', '!=', 'failed')->pluck('name');

                $sigle = InstitutsAffiche::deviner(
                    (string) $departement->nom,
                    $filieres->pluck('name')->merge($specialites)
                );

                if ($sigle) {
                    DB::table('departements')->where('id', $departement->id)
                        ->update(['section_id' => $ids[$sigle]]);
                }

                echo sprintf("  %-6s ← #%d %s (%d filière(s))\n",
                    $sigle ?? '—', $departement->id, $departement->nom, $filieres->count());
            });
    }

    public function down(): void
    {
        // Le rattachement precedent n'est pas conserve : rien a defaire.
    }
};
