<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Un choix de l'administration qui vaut pour tout l'établissement.
 */
class Reglage extends Model
{
    protected $table = 'reglages';

    protected $fillable = ['cle', 'valeur'];

    /** Le relevé de notes détaille-t-il les matières sous chaque UE ? */
    public const RELEVE_MATIERES = 'releve.afficher_matieres';

    /**
     * Poids du contrôle continu dans la moyenne, pour tout l'établissement.
     *
     * Stocké en pourcentage (« 30 » = 30 %). L'examen prend le complément.
     * Un cours qui porte ses propres credit_cc / credit_exam garde la main ;
     * ce réglage ne sert que de valeur par défaut — mais une seule, modifiable
     * à un seul endroit au lieu d'être écrite en dur dans le calcul.
     */
    public const PONDERATION_CC = 'notes.ponderation_cc';

    /** Défaut IUM : 30 % contrôle continu, 70 % examen. */
    public const PONDERATION_CC_DEFAUT = 30;

    /** Poids du contrôle continu en fraction (0–1). Tolère « 30 » comme « 0,30 ». */
    public static function ponderationCc(): float
    {
        $v = (float) static::valeur(self::PONDERATION_CC, self::PONDERATION_CC_DEFAUT);
        if ($v > 1) {
            $v = $v / 100;
        }

        return max(0.0, min(1.0, $v));
    }

    /** Poids de l'examen en fraction (0–1) : le complément du contrôle continu. */
    public static function ponderationExam(): float
    {
        return round(1 - static::ponderationCc(), 4);
    }

    public static function valeur(string $cle, mixed $defaut = null): mixed
    {
        try {
            return static::where('cle', $cle)->value('valeur') ?? $defaut;
        } catch (\Throwable) {
            // Table absente (migration pas encore passée) : le défaut tient.
            return $defaut;
        }
    }

    public static function actif(string $cle, bool $defaut = false): bool
    {
        return (bool) (int) static::valeur($cle, $defaut ? '1' : '0');
    }

    public static function fixer(string $cle, mixed $valeur): void
    {
        static::updateOrCreate(['cle' => $cle], ['valeur' => is_bool($valeur) ? (int) $valeur : $valeur]);
    }
}
