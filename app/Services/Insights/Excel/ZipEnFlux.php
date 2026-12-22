<?php

namespace App\Services\Insights\Excel;

use RuntimeException;

/**
 * Écrit une archive ZIP au fil de l'eau, sans fichier temporaire ni extension « zip ».
 *
 * Un fichier .xlsx est une archive ZIP de fichiers XML. L'image Docker de production n'a
 * pas l'extension PHP zip (ni PhpSpreadsheet) ; on écrit donc le format nous-mêmes :
 * chaque entrée est compressée (deflate, extension zlib toujours présente) et envoyée
 * dès qu'elle est produite. La taille et le CRC, inconnus au début, sont placés dans un
 * « descripteur de données » après chaque entrée (bit 3 des drapeaux), ce que Excel,
 * Numbers, LibreOffice et Google Sheets lisent tous.
 *
 * Limite : pas de ZIP64, donc moins de 4 Go par entrée et au total. Largement assez pour
 * un export d'analyse (1 million de lignes ≈ 100 Mo de XML avant compression).
 */
final class ZipEnFlux
{
    /** @var resource */
    private $sortie;

    private int $position = 0;

    private array $repertoire = [];

    private ?string $nomCourant = null;

    private int $debutCourant = 0;

    private $compresseur = null;

    private $crc = null;

    private int $tailleBrute = 0;

    private int $tailleCompressee = 0;

    private int $heureDos;

    private int $dateDos;

    /** @param resource $sortie flux ouvert en écriture (php://output, fichier…) */
    public function __construct($sortie)
    {
        $this->sortie = $sortie;
        $t = getdate();
        $this->heureDos = ($t['hours'] << 11) | ($t['minutes'] << 5) | intdiv($t['seconds'], 2);
        $this->dateDos = (max(0, $t['year'] - 1980) << 9) | ($t['mon'] << 5) | $t['mday'];
    }

    /** Ajoute une entrée dont le contenu est déjà en mémoire. */
    public function ajouter(string $nom, string $contenu): void
    {
        $this->ouvrir($nom);
        $this->ecrire($contenu);
        $this->fermer();
    }

    public function ouvrir(string $nom): void
    {
        if ($this->nomCourant !== null) {
            throw new RuntimeException("Entrée « {$this->nomCourant} » encore ouverte.");
        }
        $this->nomCourant = $nom;
        $this->debutCourant = $this->position;
        $this->compresseur = deflate_init(ZLIB_ENCODING_RAW, ['level' => 6]);
        $this->crc = hash_init('crc32b');
        $this->tailleBrute = 0;
        $this->tailleCompressee = 0;

        $this->envoyer(pack(
            'VvvvvvVVVvv',
            0x04034B50,        // signature d'en-tête local
            20,                // version requise (2.0)
            0x0808,            // bit 3 : descripteur après les données ; bit 11 : nom en UTF-8
            8,                 // deflate
            $this->heureDos,
            $this->dateDos,
            0, 0, 0,           // CRC et tailles : dans le descripteur
            strlen($nom),
            0
        ).$nom);
    }

    public function ecrire(string $donnees): void
    {
        if ($donnees === '') {
            return;
        }
        hash_update($this->crc, $donnees);
        $this->tailleBrute += strlen($donnees);
        $compresse = deflate_add($this->compresseur, $donnees, ZLIB_NO_FLUSH);
        $this->tailleCompressee += strlen($compresse);
        $this->envoyer($compresse);
    }

    public function fermer(): void
    {
        $fin = deflate_add($this->compresseur, '', ZLIB_FINISH);
        $this->tailleCompressee += strlen($fin);
        $this->envoyer($fin);

        $crc = hexdec(hash_final($this->crc));
        if ($this->tailleBrute > 0xFFFFFFFF || $this->tailleCompressee > 0xFFFFFFFF) {
            throw new RuntimeException('Entrée trop grande pour un ZIP sans ZIP64.');
        }
        $this->envoyer(pack('VVVV', 0x08074B50, $crc, $this->tailleCompressee, $this->tailleBrute));

        $this->repertoire[] = [$this->nomCourant, $crc, $this->tailleCompressee, $this->tailleBrute, $this->debutCourant];
        $this->nomCourant = null;
        $this->compresseur = null;
        $this->crc = null;
    }

    /** Écrit le répertoire central et la fin d'archive. */
    public function terminer(): void
    {
        if ($this->nomCourant !== null) {
            $this->fermer();
        }
        $debut = $this->position;
        foreach ($this->repertoire as [$nom, $crc, $compresse, $brut, $decalage]) {
            $this->envoyer(pack(
                'VvvvvvvVVVvvvvvVV',
                0x02014B50, 20, 20, 0x0808, 8,
                $this->heureDos, $this->dateDos,
                $crc, $compresse, $brut,
                strlen($nom), 0, 0, 0, 0, 0,
                $decalage
            ).$nom);
        }
        $taille = $this->position - $debut;
        $n = count($this->repertoire);
        if ($n > 0xFFFF || $debut > 0xFFFFFFFF) {
            throw new RuntimeException('Archive trop grande pour un ZIP sans ZIP64.');
        }
        $this->envoyer(pack('VvvvvVVv', 0x06054B50, 0, 0, $n, $n, $taille, $debut, 0));
        fflush($this->sortie);
    }

    private function envoyer(string $octets): void
    {
        if ($octets === '') {
            return;
        }
        fwrite($this->sortie, $octets);
        $this->position += strlen($octets);
    }
}
