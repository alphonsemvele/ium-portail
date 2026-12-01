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
