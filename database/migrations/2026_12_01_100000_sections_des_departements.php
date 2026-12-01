<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Les instituts de l'IUM (« sections ») et les réglages des documents.
 *
 * Chaque département appartient à une section, et ses filières avec lui :
 * c'est elle que le relevé de notes imprime en tête, au lieu d'une école
 * figée dans la configuration. Les trois instituts sont ceux de l'avis de
 * concours 2026-2027 ; les départements existants y sont rattachés d'après
 * leur intitulé, et se corrigent ensuite à la main dans l'écran Départements.
 *
 * La table `reglages` garde les choix de l'administration qui valent pour
 * tout l'établissement, comme l'affichage des matières sur le relevé.
 */
return new class extends Migration
{
    private const SECTIONS = [
        'ISGMM' => ['Institut Supérieur de Gestion et de Management', 'Higher Institute of Business and Management'],
        'ISTIM' => ["Institut Supérieur de Technologie et d'Ingénierie", 'Higher Institute of Technology and Engineering'],
        'ISSBM' => ['Institut Supérieur des Sciences Biomédicales', 'Higher Institute of Biomedical Sciences'],
    ];

    /** Mots de l'intitulé d'un département, dans l'ordre où on les essaie. */
    private const MOTS = [
        'ISSBM' => ['sante', 'health', 'biomedic', 'medic', 'infirm', 'pharma', 'sage-femme', 'nutrition', 'laboratoire'],
        'ISTIM' => ['informatique', 'computer', 'reseau', 'telecom', 'genie', 'engineering', 'mecani', 'electri',
                    'agronom', 'agricul', 'elevage', 'civil', 'infrastructure', 'environnement', 'technolog', 'batiment'],
        'ISGMM' => ['gestion', 'management', 'business', 'droit', 'juridique', 'law', 'tourisme', 'hotel', 'restauration',
                    'habillement', 'textile', 'culture', 'commerce', 'vente', 'marketing', 'banque', 'finance', 'comptab'],
    ];

    public function up(): void
    {
        if (! Schema::hasTable('sections')) {
            Schema::create('sections', function (Blueprint $table) {
                $table->id();
                $table->string('name', 500);
                $table->string('abbreviation');
                $table->string('code');
                $table->enum('status', ['pending', 'Success', 'failed'])->default('Success');
                $table->timestamps();
            });
        }

        if (! Schema::hasColumn('sections', 'name_en')) {
            Schema::table('sections', function (Blueprint $table) {
                $table->string('name_en', 500)->nullable()->after('name');
            });
        }

        if (! Schema::hasColumn('departements', 'section_id')) {
            Schema::table('departements', function (Blueprint $table) {
                $table->unsignedBigInteger('section_id')->nullable()->after('cycle_id')->index();
            });
        }

        if (! Schema::hasTable('reglages')) {
            Schema::create('reglages', function (Blueprint $table) {
                $table->id();
                $table->string('cle')->unique();
                $table->text('valeur')->nullable();
                $table->timestamps();
            });
        }

        $ids = [];
        foreach (self::SECTIONS as $sigle => [$fr, $en]) {
            $existante = DB::table('sections')->where('code', $sigle)->orWhere('abbreviation', $sigle)->first();

            if ($existante) {
                $ids[$sigle] = $existante->id;
                continue;
            }

            $ids[$sigle] = DB::table('sections')->insertGetId([
                'name' => $fr,
                'name_en' => $en,
                'abbreviation' => $sigle,
                'code' => $sigle,
                'status' => 'Success',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        DB::table('departements')->whereNull('section_id')->get(['id', 'nom'])
            ->each(function ($departement) use ($ids) {
                $nom = Str::lower(Str::ascii((string) $departement->nom));

                foreach (self::MOTS as $sigle => $mots) {
                    if (Str::contains($nom, $mots)) {
                        DB::table('departements')->where('id', $departement->id)
                            ->update(['section_id' => $ids[$sigle]]);

                        return;
                    }
                }
            });
    }

    public function down(): void
    {
        if (Schema::hasColumn('departements', 'section_id')) {
            Schema::table('departements', function (Blueprint $table) {
                $table->dropIndex(['section_id']);
                $table->dropColumn('section_id');
            });
        }

        if (Schema::hasColumn('sections', 'name_en')) {
            Schema::table('sections', function (Blueprint $table) {
                $table->dropColumn('name_en');
            });
        }

        Schema::dropIfExists('reglages');
    }
};
