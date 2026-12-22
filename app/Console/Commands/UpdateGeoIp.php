<?php

namespace App\Console\Commands;

use App\Services\Insights\GeoIp;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use MaxMind\Db\Reader;

/**
 * Télécharge la base libre « IP to Country Lite » de DB-IP (CC BY 4.0, mise à jour chaque
 * mois), qui donne le pays quand Cloudflare n'envoie pas l'en-tête CF-IPCountry.
 */
final class UpdateGeoIp extends Command
{
    protected $signature = 'soldier:mettre-a-jour-pays';

    protected $description = 'Met à jour la base de pays des visiteurs (DB-IP Lite)';

    public function handle(): int
    {
        $path = GeoIp::path();
        File::ensureDirectoryExists(dirname($path));
        $temp = $path.'.tmp';

        foreach ([now(), now()->subMonthNoOverflow()] as $month) {
            $url = 'https://download.db-ip.com/free/dbip-country-lite-'.$month->format('Y-m').'.mmdb.gz';
            try {
                $response = Http::timeout(120)->get($url);
            } catch (\Throwable $e) {
                $this->warn('Téléchargement impossible : '.$e->getMessage());

                continue;
            }
            $data = $response->successful() ? @gzdecode($response->body()) : false;
            if ($data !== false && $this->valid($data, $temp)) {
                rename($temp, $path);
                $this->info('Base de pays à jour (IP Geolocation by DB-IP, https://db-ip.com).');

                return self::SUCCESS;
            }
            $this->warn("Fichier absent ou invalide : {$url}");
        }

        File::delete($temp);
        $this->error('Base de pays non mise à jour (la précédente est gardée).');

        return self::FAILURE;
    }

    /** Écrit le fichier et vérifie qu'il se lit et connaît une adresse publique. */
    private function valid(string $data, string $temp): bool
    {
        File::put($temp, $data);
        try {
            $reader = new Reader($temp);
            $record = $reader->get('8.8.8.8');
            $reader->close();

            return preg_match('/^[A-Z]{2}$/', (string) ($record['country']['iso_code'] ?? '')) === 1;
        } catch (\Throwable) {
            return false;
        }
    }
}
