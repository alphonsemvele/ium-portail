<?php

namespace App\Services;

use App\Models\Cour;
use App\Models\Cycle;
use App\Models\Departement;
use App\Models\Filiere;
use App\Models\Specialite;
use App\Models\Ue;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\Cell\DataValidation;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\NamedRange;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Le classeur Excel qui sert à créer, en masse, les UE et leurs matières.
 *
 * L'administration choisit le cycle / département / filière / spécialité dans
 * des listes déroulantes (alimentées depuis la base), nomme l'UE et ses
 * matières, puis réimporte le fichier : les UE et cours manquants sont créés,
 * les existants mis à jour (appariés par leur code).
 */
class ClasseurProgramme
{
    private const LIGNE_ENTETE = 7;
    private const LIGNE_DATA = 8;

    /** Nombre de lignes de saisie prêtes (avec listes déroulantes). */
    private const LIGNES_VIDES = 300;

    /** Colonnes, dans l'ordre. */
    private const COLONNES = [
        'A' => 'Cycle',
        'B' => 'Département',
        'C' => 'Filière',
        'D' => 'Spécialité',
        'E' => "UE — Nom",
        'F' => "UE — Code",
        'G' => "UE — Crédits",
        'H' => "UE — Heures",
        'I' => 'Matière — Nom',
        'J' => 'Matière — Code',
        'K' => 'Matière — Crédits',
        'L' => 'Matière — Heures',
    ];

    // ── Génération du modèle ──────────────────────────────────────────────────

    public static function construire(): Spreadsheet
    {
        $ss = new Spreadsheet();
        $ss->getProperties()->setCreator('IUM')->setTitle('Programme — UE et matières');

        $f = $ss->getActiveSheet();
        $f->setTitle('Programme');

        $indigo = '4F46E5';
        $grisUe = 'EEF2FF';
        $grisMat = 'ECFDF5';

        // En-tête du document.
        $f->mergeCells('A1:L1');
        $f->setCellValue('A1', 'CRÉATION DES UE ET MATIÈRES');
        $f->getStyle('A1')->getFont()->setBold(true)->setSize(16)->getColor()->setRGB($indigo);

        $infos = [
            2 => 'Une ligne = une matière. Répétez l’UE (mêmes nom et code) sur chaque matière qu’elle contient.',
            3 => 'Cycle, Département, Filière et Spécialité se choisissent dans les listes déroulantes.',
            4 => 'Pour créer une UE sans matière, remplissez seulement les colonnes UE et laissez la matière vide.',
            5 => 'Crédits et heures sont des nombres. La spécialité est facultative (UE de filière).',
        ];
        foreach ($infos as $l => $txt) {
            $f->mergeCells('A'.$l.':L'.$l);
            $f->setCellValue('A'.$l, '• '.$txt);
            $f->getStyle('A'.$l)->getFont()->setItalic(true)->setSize(9)->getColor()->setRGB('6B7280');
        }

        // En-têtes de colonnes.
        foreach (self::COLONNES as $col => $titre) {
            $f->setCellValue($col.self::LIGNE_ENTETE, $titre);
        }
        $plageEntete = 'A'.self::LIGNE_ENTETE.':L'.self::LIGNE_ENTETE;
        $f->getStyle($plageEntete)->getFont()->setBold(true)->getColor()->setRGB('FFFFFF');
        $f->getStyle($plageEntete)->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB($indigo);
        $f->getStyle($plageEntete)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER)->setWrapText(true);

        // Teinte les deux blocs (UE / Matière) pour les distinguer.
        $derniereLigne = self::LIGNE_DATA + self::LIGNES_VIDES - 1;
        $f->getStyle('E'.self::LIGNE_ENTETE.':H'.$derniereLigne)->getFill()
            ->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB($grisUe);
        $f->getStyle('I'.self::LIGNE_ENTETE.':L'.$derniereLigne)->getFill()
            ->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB($grisMat);
        // L'en-tête garde le fond indigo par-dessus.
        $f->getStyle($plageEntete)->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB($indigo);

        // Bordures du tableau.
        $f->getStyle('A'.self::LIGNE_ENTETE.':L'.$derniereLigne)
            ->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN)->getColor()->setRGB('D1D5DB');

        // Largeurs.
        foreach (['A' => 16, 'B' => 20, 'C' => 22, 'D' => 22, 'E' => 26, 'F' => 14, 'G' => 11, 'H' => 11, 'I' => 28, 'J' => 14, 'K' => 12, 'L' => 11] as $col => $w) {
            $f->getColumnDimension($col)->setWidth($w);
        }
        $f->freezePane('A'.self::LIGNE_DATA);

        // ── Feuille cachée des listes + plages nommées ─────────────────────
        $listes = $ss->createSheet();
        $listes->setTitle('_listes');

        $cycles = Cycle::orderBy('name')->pluck('name')->filter()->unique()->values();
        $deps = Departement::orderBy('nom')->pluck('nom')->filter()->unique()->values();
        $fils = Filiere::orderBy('name')->pluck('name')->filter()->unique()->values();
        $spes = Specialite::orderBy('name')->pluck('name')->filter()->unique()->values();

        $colonnesListes = [
            'A' => ['Cycles', $cycles],
            'B' => ['Departements', $deps],
            'C' => ['Filieres', $fils],
            'D' => ['Specialites', $spes],
        ];
        foreach ($colonnesListes as $col => [$nom, $valeurs]) {
            $listes->setCellValue($col.'1', $nom);
            $ligne = 2;
            foreach ($valeurs as $v) {
                $listes->setCellValueExplicit($col.$ligne, (string) $v,
                    \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
                $ligne++;
            }
            $fin = max(2, $ligne - 1);
            $ss->addNamedRange(new NamedRange($nom, $listes, '$'.$col.'$2:$'.$col.'$'.$fin));
        }
        $listes->setSheetState(Worksheet::SHEETSTATE_HIDDEN);

        // ── Listes déroulantes sur les colonnes A–D ────────────────────────
        $validations = ['A' => 'Cycles', 'B' => 'Departements', 'C' => 'Filieres', 'D' => 'Specialites'];
        for ($l = self::LIGNE_DATA; $l <= $derniereLigne; $l++) {
            foreach ($validations as $col => $nom) {
                $dv = $f->getCell($col.$l)->getDataValidation();
                $dv->setType(DataValidation::TYPE_LIST);
                $dv->setErrorStyle(DataValidation::STYLE_STOP);
                $dv->setAllowBlank(true);
                $dv->setShowInputMessage(true);
                $dv->setShowErrorMessage(true);
                $dv->setShowDropDown(true);
                $dv->setErrorTitle('Valeur non listée');
                $dv->setError('Choisissez une valeur dans la liste déroulante.');
                $dv->setFormula1($nom);
            }
        }

        $ss->setActiveSheetIndex(0);

        return $ss;
    }

    public static function telecharger(): StreamedResponse
    {
        $ss = self::construire();
        $writer = new Xlsx($ss);

        return response()->streamDownload(function () use ($writer) {
            $writer->save('php://output');
        }, 'Modele_UE_et_matieres.xlsx', [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }

    // ── Import ────────────────────────────────────────────────────────────────

    /**
     * Lit le classeur rempli et crée/met à jour les UE et leurs matières.
     *
     * @return array{ues_creees:int, ues_maj:int, matieres_creees:int, matieres_maj:int, ignorees:int, erreurs:array<int,string>}
     */
    public static function importer(string $chemin): array
    {
        $r = ['ues_creees' => 0, 'ues_maj' => 0, 'matieres_creees' => 0, 'matieres_maj' => 0, 'ignorees' => 0, 'erreurs' => []];

        $ss = IOFactory::load($chemin);
        $f = $ss->getSheetByName('Programme') ?? $ss->getSheet(0);
        $derniere = $f->getHighestDataRow();

        for ($l = self::LIGNE_DATA; $l <= $derniere; $l++) {
            $val = fn ($c) => trim((string) $f->getCell($c.$l)->getValue());

            $cycleNom = $val('A');
            $depNom = $val('B');
            $filNom = $val('C');
            $speNom = $val('D');
            $ueNom = $val('E');
            $ueCode = $val('F');
            $ueCred = $val('G');
            $ueH = $val('H');
            $matNom = $val('I');
            $matCode = $val('J');
            $matCred = $val('K');
            $matH = $val('L');

            // Ligne entièrement vide : on passe sans bruit.
            if ($cycleNom === '' && $filNom === '' && $ueNom === '' && $matNom === '' && $ueCode === '') {
                continue;
            }

            // Résolution de la hiérarchie.
            $cycle = $cycleNom !== '' ? Cycle::where('name', $cycleNom)->first() : null;
            if ($cycleNom !== '' && ! $cycle) {
                $r['erreurs'][] = "Ligne $l : cycle « $cycleNom » introuvable.";
                $r['ignorees']++;
                continue;
            }

            $filiere = self::filiere($filNom, $depNom, $cycle?->id);
            if (! $filiere) {
                $r['erreurs'][] = "Ligne $l : filière « ".($filNom ?: '—')." » introuvable"
                    .($depNom ? " dans le département « $depNom »" : '').'.';
                $r['ignorees']++;
                continue;
            }

            $specialite = null;
            if ($speNom !== '') {
                $specialite = Specialite::where('name', $speNom)->where('filiere_id', $filiere->id)->first();
                if (! $specialite) {
                    $r['erreurs'][] = "Ligne $l : spécialité « $speNom » introuvable dans la filière « {$filiere->name} ».";
                    $r['ignorees']++;
                    continue;
                }
            }

            if ($ueNom === '' && $ueCode === '') {
                $r['erreurs'][] = "Ligne $l : ni nom ni code d'UE.";
                $r['ignorees']++;
                continue;
            }

            // UE : appariée par code (dans la filière), sinon par nom.
            $ue = self::trouverUe($ueCode, $ueNom, $filiere->id, $specialite?->id);
            $examenId = $filiere->examen_id;

            if (! $ue) {
                $ue = new Ue();
                $ue->name = $ueNom ?: $ueCode;
                $ue->code = $ueCode ?: 'UE-'.Str::upper(Str::random(6));
                $ue->filiere_id = $filiere->id;
                $ue->specialite_id = $specialite?->id;
                $ue->cycle_id = $filiere->cycle_id;
                $ue->examen_id = $examenId;
                $ue->credits = self::entier($ueCred);
                if (self::colonneExiste('ues', 'hour_number')) {
                    $ue->hour_number = self::entier($ueH);
                }
                $ue->status = 'Success';
                $ue->save();
                $r['ues_creees']++;
            } else {
                if ($ueNom !== '') $ue->name = $ueNom;
                if ($ueCred !== '') $ue->credits = self::entier($ueCred);
                if ($ueH !== '' && self::colonneExiste('ues', 'hour_number')) $ue->hour_number = self::entier($ueH);
                if ($specialite) $ue->specialite_id = $specialite->id;
                $ue->save();
                $r['ues_maj']++;
            }

            // Matière (facultative).
            if ($matNom === '' && $matCode === '') {
                continue;
            }

            $cours = self::trouverCours($matCode, $matNom, $ue->id);
            if (! $cours) {
                $cours = new Cour();
                $cours->name = $matNom ?: $matCode;
                $cours->code = $matCode ?: 'C-'.Str::upper(Str::random(6));
                $cours->ue_id = $ue->id;
                $cours->filiere_id = $filiere->id;
                $cours->specialite_id = $specialite?->id;
                $cours->cycle_id = $filiere->cycle_id;
                $cours->examen_id = $examenId;
                $cours->credit = self::entier($matCred);
                $cours->hour_number = self::entier($matH);
                $cours->status = 'Success';
                $cours->save();
                $r['matieres_creees']++;
            } else {
                if ($matNom !== '') $cours->name = $matNom;
                if ($matCred !== '') $cours->credit = self::entier($matCred);
                if ($matH !== '') $cours->hour_number = self::entier($matH);
                $cours->save();
                $r['matieres_maj']++;
            }
        }

        return $r;
    }

    /** Filière par nom, dans le département (et le cycle) quand ils sont donnés. */
    private static function filiere(string $nom, string $depNom, ?int $cycleId): ?Filiere
    {
        if ($nom === '') {
            return null;
        }
        $q = Filiere::where('name', $nom);
        if ($depNom !== '') {
            $dep = Departement::where('nom', $depNom)
                ->when($cycleId, fn ($x) => $x->where('cycle_id', $cycleId))
                ->first();
            if (! $dep) {
                return null;
            }
            $q->where('departement_id', $dep->id);
        } elseif ($cycleId) {
            $q->where('cycle_id', $cycleId);
        }

        return $q->first();
    }

    private static function trouverUe(string $code, string $nom, int $filiereId, ?int $specialiteId): ?Ue
    {
        $q = Ue::where('filiere_id', $filiereId);
        if ($specialiteId) {
            $q->where(fn ($x) => $x->where('specialite_id', $specialiteId)->orWhereNull('specialite_id'));
        }
        if ($code !== '') {
            return (clone $q)->where('code', $code)->first();
        }

        return $q->where('name', $nom)->first();
    }

    private static function trouverCours(string $code, string $nom, int $ueId): ?Cour
    {
        $q = Cour::where('ue_id', $ueId);
        if ($code !== '') {
            return (clone $q)->where('code', $code)->first();
        }

        return $q->where('name', $nom)->first();
    }

    /** Un entier propre à partir d'une cellule (« 3 », « 3,0 », vide → 0). */
    private static function entier(string $brut): int
    {
        $t = str_replace(',', '.', trim($brut));

        return is_numeric($t) ? (int) round((float) $t) : 0;
    }

    /** Cache des colonnes existantes, pour tolérer un schéma sans hour_number. */
    private static array $colonnes = [];

    private static function colonneExiste(string $table, string $colonne): bool
    {
        $cle = $table.'.'.$colonne;
        if (! array_key_exists($cle, self::$colonnes)) {
            self::$colonnes[$cle] = \Illuminate\Support\Facades\Schema::hasColumn($table, $colonne);
        }

        return self::$colonnes[$cle];
    }
}
