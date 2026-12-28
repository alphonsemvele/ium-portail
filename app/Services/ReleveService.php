<?php

namespace App\Services;

use App\Models\Departement;
use App\Models\Note;
use App\Models\Reglage;
use App\Models\Section;
use App\Models\User;
use App\Support\AnneeAcademique;

class ReleveService
{
    /**
     * Agrège les notes d'un étudiant par UE (compensation : les crédits d'une UE
     * sont acquis en bloc dès lors que sa moyenne pondérée atteint 10/20) et
     * renvoie [$sessions, $globalStats] tel qu'attendu par la vue pdf.releve-etudiant.
     */
    public static function build(User $etudiant, ?int $examenId = null): array
    {
        $notesQuery = Note::where('etudiant_id', $etudiant->id)->with(['cours.ue', 'examen']);
        if ($examenId) {
            $notesQuery->where('examen_id', $examenId);
        }
        $notes = $notesQuery->get();

        // Pondération par défaut de l'établissement (réglage admin), lue une
        // seule fois : un cours qui porte la sienne garde la main.
        $defCc = Reglage::ponderationCc();
        $defExam = Reglage::ponderationExam();

        $sessions = [];

        foreach ($notes as $note) {
            $cours = $note->cours;
            if (!$cours) continue;

            $examFinal = ($note->rattrapage !== null && $note->rattrapage > ($note->exam ?? 0))
                ? $note->rattrapage : $note->exam;
            // Pondération (par cours si définie, sinon le défaut de
            // l'établissement), identique à la saisie des notes.
            $wCc = (float) ($cours->credit_cc ?? $defCc);
            $wExam = (float) ($cours->credit_exam ?? $defExam);
            $moy = ($note->cc !== null && $examFinal !== null)
                ? round($wCc * $note->cc + $wExam * $examFinal, 2)
                : ($note->valeur !== null ? (float) $note->valeur : null);

            $credit = (int) ($cours->credit ?? 0);

            $sk = $note->examen->id ?? 0;
            $st = $note->examen->titre ?? 'Session non définie';
            if (!isset($sessions[$sk])) {
                $sessions[$sk] = [
                    'titre' => $st,
                    // Ce que le releve imprime en tete de session.
                    'libelle' => $note->examen?->libelleAffiche() ?? $st,
                    // Le titre de la session porte le niveau et le semestre :
                    // « M1-S8 » se lit « Master 1, semestre 8 ».
                    'niveau' => self::niveau($st),
                    'semestre' => self::semestre($st),
                    'ues' => [],
                ];
            }

            $uk = $cours->ue->id ?? 0;
            $un = $cours->ue->name ?? 'Autres matières';
            $uc = $cours->ue->code ?? '';
            if (!isset($sessions[$sk]['ues'][$uk])) {
                $sessions[$sk]['ues'][$uk] = [
                    'name' => $un,
                    'code' => $uc,
                    // Les credits declares sur l'unite d'enseignement font foi.
                    'declares' => (int) ($cours->ue->credits ?? 0),
                    'lignes' => [],
                ];
            }

            $sessions[$sk]['ues'][$uk]['lignes'][] = [
                'code' => self::codeOfficiel($cours->code),
                'nom' => $cours->name,
                'credit' => $credit,
                'moy' => $moy,
                'session_date' => $note->examen->date ?? null,
            ];
        }

        $totCredits = 0; $totValides = 0; $sumPonderee = 0; $matieres = 0;

        foreach ($sessions as $sk => &$session) {
            $sessionCredits = 0; $sessionValides = 0;

            foreach ($session['ues'] as $uk => &$ue) {
                // Le poids sert a la moyenne de l'UE : il vient des matieres.
                // Les credits imprimes, eux, sont ceux declares sur l'UE.
                $poids = 0; $ueSomme = 0; $ueDate = null;

                foreach ($ue['lignes'] as $l) {
                    $poids += $l['credit'];
                    if ($l['moy'] !== null) {
                        $ueSomme += $l['moy'] * $l['credit'];
                        $matieres++;
                    }
                    if ($l['session_date'] && (!$ueDate || $l['session_date'] > $ueDate)) {
                        $ueDate = $l['session_date'];
                    }
                }

                // L'UE porte ses credits ; a defaut seulement, on les somme.
                $ueCredits = $ue['declares'] > 0 ? $ue['declares'] : $poids;

                $ueMoy = $poids > 0 ? round($ueSomme / $poids, 2) : null;
                $ueValide = $ueMoy !== null && $ueMoy >= 10;
                $ueCreditsValides = $ueValide ? $ueCredits : 0;

                foreach ($ue['lignes'] as &$l) {
                    $l['credits_valides'] = $ueValide ? $l['credit'] : 0;
                    $l['session'] = self::periode($l['session_date'], $session['semestre']);
                    unset($l['session_date']);
                }
                unset($l);

                unset($ue['declares']);
                $ue['credits'] = $ueCredits;
                $ue['moy'] = $ueMoy;
                $ue['credits_valides'] = $ueCreditsValides;
                $ue['cote'] = self::cote($ueMoy);
                $ue['session'] = self::periode($ueDate, $session['semestre']);

                $ue['annee'] = AnneeAcademique::pour($ueDate);

                $sessionCredits += $ueCredits;
                $sessionValides += $ueCreditsValides;

                $sumPonderee += $ueMoy !== null ? $ueMoy * $ueCredits : 0;
                $totCredits += $ueCredits;
                $totValides += $ueCreditsValides;
            }
            unset($ue);

            $session['credits'] = $sessionCredits;
            $session['valides'] = $sessionValides;
            $session['annee'] = collect($session['ues'])->pluck('annee')->filter()->first();
        }
        unset($session);

        $annees = collect($sessions)->pluck('annee')->filter()->unique()->values();

        $globalStats = [
            'moy' => $totCredits ? round($sumPonderee / $totCredits, 2) : null,
            // Ce que l'en-tete annonce : l'annee et le niveau du releve.
            'annee' => $annees->count() === 1 ? $annees->first() : $annees->implode(' — '),
            'niveau' => collect($sessions)->pluck('niveau')->filter()->last(),
            // Un relevé porte sur un semestre : celui de sa session.
            'semestre' => self::libelleSemestre(collect($sessions)->pluck('titre')->last()),
            'credits' => $totCredits,
            'valides' => $totValides,
            'reste' => max($totCredits - $totValides, 0),
            'matieres' => $matieres,
        ];

        return [$sessions, $globalStats];
    }

    /**
     * Les sessions d'examen où l'étudiant a des notes, de la plus récente à la
     * plus ancienne : un relevé porte sur l'une d'elles, c'est-à-dire sur un
     * semestre.
     *
     * @return \Illuminate\Support\Collection<int, \App\Models\Examen>
     */
    public static function sessionsDe(User $etudiant)
    {
        return Note::where('etudiant_id', $etudiant->id)
            ->with('examen')
            ->get()
            ->pluck('examen')
            ->filter()
            ->unique('id')
            ->sortByDesc(fn ($examen) => [$examen->date, $examen->id])
            ->values();
    }

    /**
     * L'institut dont relève l'étudiant : celui du département de sa filière
     * (ou de la filière de sa spécialité). L'institut est porté par le
     * département et coiffe tout ce qui est en dessous. Le relevé
     * l'imprime en tête.
     */
    public static function sectionDe(User $etudiant): ?Section
    {
        $filiere = $etudiant->filiere ?? $etudiant->specialite?->filiere;

        $departement = $filiere?->departement
            ?? ($etudiant->departement_id ? Departement::find($etudiant->departement_id) : null);

        $section = $departement?->section;

        return $section && $section->status !== 'failed' ? $section : null;
    }

    /** Le relevé détaille-t-il les matières sous chaque UE ? Choix de l'administration. */
    public static function afficherMatieres(): bool
    {
        return Reglage::actif(Reglage::RELEVE_MATIERES);
    }

    /** La session la plus récente : celle qu'un relevé sans précision désigne. */
    public static function derniereSession(User $etudiant): ?int
    {
        return self::sessionsDe($etudiant)->first()?->id;
    }

    /** Le semestre lu dans le titre d'une session, pour l'afficher au complet. */
    public static function libelleSemestre(?string $titre): ?string
    {
        $court = $titre !== null ? self::semestre($titre) : null;

        return $court ? 'Semestre '.ltrim($court, 'Ss') : null;
    }

    /**
     * Le code imprimé sur le relevé.
     *
     * Les matières créées sans code en reçoivent un, tiré au sort
     * (« C-IRHJKD ») : il n'a aucune valeur officielle et n'a rien à faire
     * sur un document signé. Seuls les codes du programme validé sortent.
     */
    private static function codeOfficiel(?string $code): string
    {
        $code = trim((string) $code);

        return preg_match('/^C-[A-Za-z0-9]{5,8}$/', $code) === 1 ? '' : $code;
    }

    /**
     * Le niveau, lu dans le titre de la session.
     *
     * « M1-S8 » porte son annee : Master 1. « BTS-S1 » ne porte que son
     * semestre : deux semestres font une annee, S1 et S2 sont donc la
     * premiere.
     */
    public static function niveau(string $titre): ?string
    {
        $cycles = ['L' => 'Licence', 'M' => 'Master', 'D' => 'Doctorat', 'P' => 'Prépa'];

        if (preg_match('/^\s*([A-Za-z]+)\s*(\d)/', $titre, $trouve) === 1) {
            $lettre = mb_strtoupper(mb_substr($trouve[1], 0, 1));

            return ($cycles[$lettre] ?? mb_strtoupper($trouve[1])).' '.$trouve[2];
        }

        if (preg_match('/^\s*([A-Za-z]+)[^A-Za-z]*S\s*(\d+)/i', $titre, $trouve) === 1) {
            return mb_strtoupper($trouve[1]).' '.(int) ceil(((int) $trouve[2]) / 2);
        }

        return null;
    }

    /** « S8 » à partir d'un titre de session « M1-S8 ». */
    public static function semestre(string $titre): ?string
    {
        return preg_match('/S\s*(\d+)/i', $titre, $trouve) === 1 ? 'S'.$trouve[1] : null;
    }

    /**
     * Ce qu'annonce la colonne de droite : l'année académique et le semestre,
     * et non plus le mois de la session d'examen.
     */
    private static function periode(?\DateTimeInterface $date, ?string $semestre): string
    {
        $annee = AnneeAcademique::pour($date);

        return trim(collect([$annee, $semestre])->filter()->implode(' · ')) ?: '—';
    }

    /**
     * Cote lettre sur une moyenne /20 (barème IUM Ndazoa).
     */
    public static function cote(?float $moy): string
    {
        if ($moy === null) return '—';
        return match (true) {
            $moy < 6  => 'F',
            $moy < 8  => 'D',
            $moy < 9  => 'D+',
            $moy < 10 => 'C-',
            $moy < 11 => 'C',
            $moy < 12 => 'C+',
            $moy < 13 => 'B-',
            $moy < 14 => 'B',
            $moy < 15 => 'B+',
            $moy < 16 => 'A-',
            default   => 'A',
        };
    }
}
