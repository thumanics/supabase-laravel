<?php

namespace App\Helpers;

use App\Models\Role;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Normalizer;

class Helpers
{
    public static function ensureDirectoryExists($disk, $directory)
    {
        try {
            $storage = Storage::disk($disk);

            // Check if the directory exists
            if (! $storage->exists($directory)) {
                // Create an empty file in the directory to ensure it exists.
                // Object stores have no real directories, only key prefixes,
                // so a placeholder object is what makes the prefix appear.
                $storage->put($directory.'/.gitkeep', '');
                Log::info("Directory created: {$directory}");

                return true;
            }

            return true;
        } catch (\Exception $e) {
            Log::error("Failed to create directory {$directory} on disk {$disk}: ".$e->getMessage());

            // Don't throw the exception, just log it to prevent app from crashing
            return false;
        }
    }

    /**
     * Supprime les accents d'une chaîne.
     */
    public static function removeAccents($str)
    {
        return preg_replace('/[\x{0300}-\x{036F}]/u', '', Normalizer::normalize($str, Normalizer::FORM_D));
    }

    /**
     * Formate une date pour la base de données selon les préférences.
     *
     * @return string
     */
    public static function DbDateFormat($value)
    {
        $pref = DB::table('preferences')->where('category', 'preference')->get();

        // Sécurité si la préférence n'existe pas
        if (! isset($pref[3])) {
            return date('Y-m-d', strtotime($value));
        }

        $preference = $pref[3]->value;
        $separators = ['/', '.', ' ', '-'];

        // Normalisation du format préféré
        $data = explode('-', str_replace($separators, '-', $preference));
        $mm = $data[0] ?? null;

        if ($mm == 'mm') {
            $dateInfo = str_replace($separators, '-', $value);
            $dataStream = explode('-', $dateInfo);

            if (count($dataStream) >= 3) {
                $month = $dataStream[0];
                $day = $dataStream[1];
                $year = $dataStream[2];
                $value = $day.'-'.$month.'-'.$year;
            }
        } else {
            $value = str_replace($separators, '-', $value);
        }

        return date('Y-m-d', strtotime($value));
    }

    /**
     * Formate une date pour l'affichage selon les préférences.
     *
     * @return string
     */
    public static function formatDate($value)
    {
        $prefData = DB::table('preferences')->where('category', 'preference')->get();

        if ($prefData->isEmpty() || ! isset($prefData[1], $prefData[2])) {
            return date('Y-m-d', strtotime($value));
        }

        $formatOption = $prefData[1]->value;
        $separator = $prefData[2]->value;
        $format = 'Y-m-d';

        switch ($formatOption) {
            case '0':
                $format = 'Y'.$separator.'m'.$separator.'d';
                break; // yyyy-mm-dd
            case '1':
                $format = 'd'.$separator.'m'.$separator.'Y';
                break; // dd-mm-yyyy
            case '2':
                $format = 'm'.$separator.'d'.$separator.'Y';
                break; // mm-dd-yyyy
            case '3':
                $format = 'd'.$separator.'M'.$separator.'Y';
                break; // D-M-yyyy
            case '4':
                $format = 'Y'.$separator.'M'.$separator.'d';
                break; // yyyy-mm-D
        }

        return date($format, strtotime($value));
    }

    public static function getLastOneMonthDates()
    {
        $data = [];
        for ($j = 30; $j > -1; $j--) {
            $data[30 - $j] = date('d-m', strtotime(" -$j day"));
        }

        return $data;
    }

    public static function thirtyDaysNameList()
    {
        $data = [];
        for ($j = 30; $j > -1; $j--) {
            $data[30 - $j] = date('d M', strtotime("-$j day"));
        }

        return $data;
    }

    public static function getLastSixMonthName()
    {
        $data = [];
        for ($j = 5; $j >= 0; $j--) {
            $data[5 - $j] = date('F-Y', strtotime(" -$j month"));
        }

        return $data;
    }

    public static function getLastSixMonthNumber()
    {
        $data = [];
        for ($j = 5; $j >= 0; $j--) {
            $data[5 - $j] = date('n-Y', strtotime(" -$j month"));
        }

        return $data;
    }

    public static function previousDate()
    {
        $preDate = date('Y-m-d', strtotime('-5 month'));
        $preday = date('d', strtotime($preDate)) - 1;
        $newdate = strtotime("-$preday day", strtotime($preDate));

        return date('Y-m-j', $newdate);
    }

    public static function memberRole($user_id)
    {
        $roleRecord = DB::table('model_has_roles')->where('model_id', $user_id)->first();

        if ($roleRecord) {
            $role = Role::find($roleRecord->role_id);
            if ($role) {
                return ucwords(str_replace('_', ' ', $role->name));
            }
        }

        return '';
    }

    public static function showLogo()
    {
        $path = 'uploads/compagnylogo/logo.png';
        $disk = config('filesystems.default');

        if (Storage::disk($disk)->exists($path)) {
            return Storage::disk($disk)->url($path);
        }

        // Utilisation de asset() pour générer le lien complet correctement
        return asset('assets/img/app/logo.png');
    }
}
