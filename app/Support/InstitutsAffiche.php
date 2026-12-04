<?php

namespace App\Support;

use Illuminate\Support\Str;

/**
 * Les trois instituts de l'IUM et leurs filières, tels que les donne l'avis
 * de concours 2026-2027 (« Nos instituts & filières »).
 *
 * Sert à rattacher un département à son institut : on compare l'intitulé du
 * département, de ses filières et de ses spécialités au vocabulaire de
 * l'affiche, et l'institut qui y trouve le plus d'échos l'emporte.
 */
class InstitutsAffiche
{
    public const INSTITUTS = [
        'ISGMM' => ['Institut Supérieur de Gestion et de Management', 'Higher Institute of Business and Management'],
        'ISTIM' => ["Institut Supérieur de Technologie et d'Ingénierie", 'Higher Institute of Technology and Engineering'],
        'ISSBM' => ['Institut Supérieur des Sciences Biomédicales', 'Higher Institute of Biomedical Sciences'],
    ];

    /**
     * Filières et spécialités de l'affiche, réduites à leurs mots porteurs
     * (sans accents, en minuscules), plus leurs équivalents anglais.
     */
    public const VOCABULAIRE = [
        'ISGMM' => [
            // Filière Gestion
            'gestion', 'assurance', 'ctd', 'banque', 'finance', 'qualite', 'comptab', 'transport',
            'logistique', 'ressources humaines', 'evenementiel', 'management',
            // Commerce et Vente
            'commerce', 'vente', 'marketing',
            // Carrières juridiques
            'juridique', 'droit', 'douane', 'transit', 'foncier', 'domanial', 'sciences politiques',
            // Tourisme, Hôtellerie, Restauration
            'tourisme', 'hotel', 'restauration', 'culinaire', 'hebergement',
            // Arts et Métiers de la Culture
            'arts', 'culture', 'habillement', 'textile',
            // Anglais
            'business', 'accounting', 'banking', 'law', 'human resource', 'tourism', 'hospitality',
        ],
        'ISTIM' => [
            // Agriculture et Élevage
            'agricul', 'elevage', 'agronom', 'production vegetale', 'production animale', 'agro',
            'aquaculture', 'pastoral',
            // Génie électrique
            'genie electrique', 'electrotechnique', 'electronique', 'energies renouvelables',
            // Réseaux / Télécommunications
            'reseau', 'telecom',
            // Génie civil
            'genie civil', 'batiment', 'travaux publics', 'geometre', 'topograph', 'urbanisme',
            'menuiserie', 'ebenisterie', 'architecture', 'geotechni', 'infrastructure', 'environnement',
            // Génie informatique
            'informatique', 'logiciel', 'automatisme', 'infographie', 'webdesign', 'numerique',
            // Génie mécanique et productique
            'mecani', 'productique', 'construction metallique', 'chaudronnerie', 'soudure', 'marine',
            'automobile',
            // Anglais
            'engineering', 'computer', 'network', 'welding', 'boiler', 'electrical', 'civil',
        ],
        'ISSBM' => [
            // Études médico-sanitaires
            'medico', 'sanitaire', 'infirmi', 'sage-femme', 'maieuti', 'sante', 'kinesitherap',
            'reeducation', 'nutrition', 'dietetique', 'odontostomatologie',
            // Sciences techniques et biomédicales
            'laboratoire', 'pharmac', 'imagerie', 'radiologie', 'biologie', 'biomedic',
            // Anglais
            'nursing', 'health', 'midwi', 'medical', 'laboratory',
        ],
    ];

    /**
     * L'institut dont relèvent ces intitulés, ou null si l'affiche n'en dit
     * rien. Le nom du département pèse double : c'est lui qu'on rattache.
     *
     * @param  string  $departement  intitulé du département
     * @param  iterable<string>  $dessous  intitulés de ses filières et spécialités
     */
    public static function deviner(string $departement, iterable $dessous = []): ?string
    {
        $scores = array_fill_keys(array_keys(self::VOCABULAIRE), 0);

        $textes = [[$departement, 2]];
        foreach ($dessous as $intitule) {
            $textes[] = [(string) $intitule, 1];
        }

        foreach ($textes as [$texte, $poids]) {
            $texte = Str::lower(Str::ascii($texte));
            foreach (self::VOCABULAIRE as $sigle => $mots) {
                foreach ($mots as $mot) {
                    if (str_contains($texte, $mot)) {
                        $scores[$sigle] += $poids;
                    }
                }
            }
        }

        arsort($scores);
        $premier = array_key_first($scores);

        return $scores[$premier] > 0 ? $premier : null;
    }
}
