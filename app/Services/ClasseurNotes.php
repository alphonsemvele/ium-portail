<?php

namespace App\Services;

use App\Models\Cour;
use App\Models\Examen;
use App\Models\Note;
use App\Models\User;
use Illuminate\Support\Collection;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Cell\DataValidation;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Le classeur Excel que l'on distribue aux enseignants pour saisir les notes
 * d'un cours (contrôle continu et examen), puis que l'on réimporte pour
 * enregistrer ces notes.
 *
 * Une note appartient à un triplet (examen, étudiant, cours) : c'est ainsi que
 * le relevé la lit. Le modèle et l'import s'y tiennent, et une feuille cachée
 * « _ref » porte les identifiants pour éviter d'importer le fichier d'un autre
 * cours par mégarde.
 */
class ClasseurNotes
{
    /** Première ligne des en-têtes de colonnes dans la feuille « Notes ». */
    private const LIGNE_ENTETE = 7;

    /** Première ligne de données (un étudiant par ligne). */
    private const LIGNE_DATA = 8;

    /** La note maximale : CC comme examen sont sur 20. */
    private const NOTE_MAX = 20;

    /** Les étudiants d'un cours : ceux de sa spécialité, hors comptes supprimés. */
    public static function etudiants(Cour $cours): Collection
    {
        return User::where('specialite_id', $cours->specialite_id)
            ->where('role', 'student')
            ->where('status', '!=', 'failed')
            ->orderBy('name')
            ->get();
    }

    /** Un nom de fichier sûr, sans accents ni caractères interdits. */
    private static function nomFichier(Examen $examen, Cour $cours): string
    {
        $brut = 'Notes_'.($cours->code ?: 'cours').'_'.($examen->titre ?: 'examen');
        $sans = preg_replace('/[^A-Za-z0-9_\-]+/', '_', $brut);

        return trim($sans, '_').'.xlsx';
    }

    /**
     * Construit le classeur : une feuille « Notes » lisible pour l'enseignant,
     * et une feuille cachée « _ref » avec les identifiants pour l'import.
     */
    public static function construire(Examen $examen, Cour $cours): Spreadsheet
    {
        $ss = new Spreadsheet();
        $ss->getProperties()
            ->setCreator('IUM')
            ->setTitle('Saisie des notes')
            ->setDescription('Modèle de saisie des notes — '.($cours->code ?? ''));

        $f = $ss->getActiveSheet();
        $f->setTitle('Notes');

        $indigo = '4F46E5';
        $gris = 'F3F4F6';

        // ── En-tête du document ────────────────────────────────────────────
        $f->mergeCells('A1:D1');
        $f->setCellValue('A1', 'SAISIE DES NOTES');
        $f->getStyle('A1')->getFont()->setBold(true)->setSize(16)->getColor()->setRGB($indigo);

        $lignesInfo = [
            2 => ['Examen', ($examen->titre ?? '—').'  ·  '.$examen->libelleAffiche()],
            3 => ['Cours', ($cours->code ? $cours->code.' — ' : '').($cours->name ?? '—')],
            4 => ['Barème', 'Contrôle continu (CC) et Examen, chacun noté sur '.self::NOTE_MAX.'.'],
            5 => ['Consigne', "N'inscrivez que les notes. Ne modifiez ni le matricule ni le nom."],
        ];
        foreach ($lignesInfo as $ligne => [$cle, $val]) {
            $f->setCellValue('A'.$ligne, $cle.' :');
            $f->getStyle('A'.$ligne)->getFont()->setBold(true);
            $f->mergeCells('B'.$ligne.':D'.$ligne);
            $f->setCellValue('B'.$ligne, $val);
        }

        // ── En-têtes de colonnes ───────────────────────────────────────────
        $entetes = ['Matricule', 'Nom et prénom', 'CC /'.self::NOTE_MAX, 'Examen /'.self::NOTE_MAX];
        foreach ($entetes as $i => $titre) {
            $col = chr(ord('A') + $i);
            $f->setCellValue($col.self::LIGNE_ENTETE, $titre);
        }
        $plageEntete = 'A'.self::LIGNE_ENTETE.':D'.self::LIGNE_ENTETE;
        $f->getStyle($plageEntete)->getFont()->setBold(true)->getColor()->setRGB('FFFFFF');
        $f->getStyle($plageEntete)->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB($indigo);
        $f->getStyle($plageEntete)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);

        // ── Une ligne par étudiant ─────────────────────────────────────────
        $etudiants = self::etudiants($cours);

        // Notes déjà saisies pour ce cours : on les pré-remplit (correction).
        $dejaSaisies = Note::where('examen_id', $examen->id)
            ->where('cours_id', $cours->id)
            ->get()
            ->keyBy('etudiant_id');

        $ligne = self::LIGNE_DATA;
        foreach ($etudiants as $etu) {
            $note = $dejaSaisies->get($etu->id);
            $nom = trim(($etu->name ?? '').' '.($etu->lastname ?? ''));

            $f->setCellValueExplicit('A'.$ligne, (string) ($etu->matricule ?? ''),
                \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
            $f->setCellValue('B'.$ligne, $nom);
            if ($note && $note->cc !== null) {
                $f->setCellValue('C'.$ligne, (float) $note->cc);
            }
            if ($note && $note->exam !== null) {
                $f->setCellValue('D'.$ligne, (float) $note->exam);
            }
            $ligne++;
        }
        $derniere = $ligne - 1;

        // ── Mise en forme du tableau ───────────────────────────────────────
        if ($derniere >= self::LIGNE_DATA) {
            $plage = 'A'.self::LIGNE_ENTETE.':D'.$derniere;
            $f->getStyle($plage)->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN);

            // Matricule + nom en lecture seule (gris) ; notes centrées.
            $plageFixe = 'A'.self::LIGNE_DATA.':B'.$derniere;
            $f->getStyle($plageFixe)->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB($gris);
            $f->getStyle('C'.self::LIGNE_DATA.':D'.$derniere)
                ->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);

            // Garde-fou : les notes doivent rester entre 0 et 20.
            for ($l = self::LIGNE_DATA; $l <= $derniere; $l++) {
                foreach (['C', 'D'] as $col) {
                    $v = $f->getCell($col.$l)->getDataValidation();
                    $v->setType(DataValidation::TYPE_DECIMAL);
                    $v->setOperator(DataValidation::OPERATOR_BETWEEN);
                    $v->setFormula1('0');
                    $v->setFormula2((string) self::NOTE_MAX);
                    $v->setAllowBlank(true);
                    $v->setShowErrorMessage(true);
                    $v->setErrorTitle('Note invalide');
                    $v->setError('La note doit être comprise entre 0 et '.self::NOTE_MAX.'.');
                }
            }
        }

        $f->getColumnDimension('A')->setWidth(16);
        $f->getColumnDimension('B')->setWidth(34);
        $f->getColumnDimension('C')->setWidth(12);
        $f->getColumnDimension('D')->setWidth(12);
        $f->freezePane('A'.self::LIGNE_DATA);

        // ── Feuille de référence cachée (identifiants) ─────────────────────
        $ref = $ss->createSheet();
        $ref->setTitle('_ref');
        $ref->setCellValue('A1', 'examen_id');
        $ref->setCellValue('B1', $examen->id);
        $ref->setCellValue('A2', 'cours_id');
        $ref->setCellValue('B2', $cours->id);
        $ref->setCellValue('A3', 'specialite_id');
        $ref->setCellValue('B3', $cours->specialite_id);
        $ref->setSheetState(\PhpOffice\PhpSpreadsheet\Worksheet\Worksheet::SHEETSTATE_HIDDEN);

        $ss->setActiveSheetIndex(0);

        return $ss;
    }

    /** Génère le classeur et le renvoie en téléchargement. */
    public static function telecharger(Examen $examen, Cour $cours): StreamedResponse
    {
        $ss = self::construire($examen, $cours);
        $writer = new Xlsx($ss);
        $nom = self::nomFichier($examen, $cours);

        return response()->streamDownload(function () use ($writer) {
            $writer->save('php://output');
        }, $nom, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }

    /** Lit un identifiant de la feuille « _ref », ou null si elle manque. */
    private static function ref(Spreadsheet $ss, string $cle): ?int
    {
        $feuille = $ss->getSheetByName('_ref');
        if (! $feuille) {
            return null;
        }
        $lignes = ['examen_id' => 1, 'cours_id' => 2, 'specialite_id' => 3];
        $l = $lignes[$cle] ?? null;

        return $l ? (int) $feuille->getCell('B'.$l)->getValue() : null;
    }

    /**
     * Importe un classeur rempli et enregistre les notes.
     *
     * Le contexte (examen, cours) vient de la page : on vérifie que le fichier
     * déposé correspond bien, puis on enregistre chaque ligne par matricule.
     *
     * @return array{importees:int, ignorees:array<int,string>, erreurs:array<int,string>, hors_cours:bool}
     */
    public static function importer(Examen $examen, Cour $cours, string $chemin, int $validePar): array
    {
        $resultat = ['importees' => 0, 'ignorees' => [], 'erreurs' => [], 'hors_cours' => false];

        $ss = IOFactory::load($chemin);

        // Le fichier déposé est-il bien celui de CE cours / CET examen ?
        $refExamen = self::ref($ss, 'examen_id');
        $refCours = self::ref($ss, 'cours_id');
        if (($refExamen !== null && $refExamen !== $examen->id)
            || ($refCours !== null && $refCours !== $cours->id)) {
            $resultat['hors_cours'] = true;

            return $resultat;
        }

        $feuille = $ss->getSheetByName('Notes') ?? $ss->getSheet(0);

        // Les étudiants du cours, indexés par matricule (insensible à la casse).
        $parMatricule = self::etudiants($cours)->keyBy(
            fn ($e) => mb_strtolower(trim((string) $e->matricule))
        );

        $derniere = $feuille->getHighestDataRow();
        for ($l = self::LIGNE_DATA; $l <= $derniere; $l++) {
            $matricule = trim((string) $feuille->getCell('A'.$l)->getValue());
            if ($matricule === '') {
                continue;
            }

            $etu = $parMatricule->get(mb_strtolower($matricule));
            if (! $etu) {
                $resultat['ignorees'][] = $matricule.' (introuvable dans ce cours)';
                continue;
            }

            [$cc, $errCc] = self::lireNote($feuille->getCell('C'.$l)->getValue());
            [$exam, $errExam] = self::lireNote($feuille->getCell('D'.$l)->getValue());

            if ($errCc || $errExam) {
                $resultat['erreurs'][] = $matricule.' : '.trim(($errCc ?? '').' '.($errExam ?? ''));
                continue;
            }

            // Ligne entièrement vide : rien à enregistrer pour cet étudiant.
            if ($cc === null && $exam === null) {
                continue;
            }

            $note = Note::firstOrNew([
                'examen_id' => $examen->id,
                'etudiant_id' => $etu->id,
                'cours_id' => $cours->id,
            ]);
            if ($cc !== null) {
                $note->cc = $cc;
            }
            if ($exam !== null) {
                $note->exam = $exam;
            }
            $note->validee_par = $validePar;
            $note->validee_at = now();
            $note->save();

            $resultat['importees']++;
        }

        return $resultat;
    }

    /**
     * Lit une cellule de note : null si vide, sinon un flottant 0–20.
     *
     * @return array{0: ?float, 1: ?string} [valeur, message d'erreur]
     */
    private static function lireNote(mixed $brut): array
    {
        if ($brut === null || trim((string) $brut) === '') {
            return [null, null];
        }

        $txt = str_replace(',', '.', trim((string) $brut));
        if (! is_numeric($txt)) {
            return [null, 'note illisible'];
        }

        $val = (float) $txt;
        if ($val < 0 || $val > self::NOTE_MAX) {
            return [null, 'note hors de 0–'.self::NOTE_MAX];
        }

        return [round($val, 2), null];
    }
}
