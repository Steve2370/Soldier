<?php

namespace App\Services\Insights\Excel;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use InvalidArgumentException;
use RuntimeException;

/**
 * Classeur Excel (.xlsx) écrit en continu, pensé pour l'analyse de données.
 *
 * Chaque onglet de données devient un vrai « tableau » Excel : en-tête figé, filtres,
 * lignes alternées, et un nom (ex. « Membres ») utilisable dans les formules, les
 * tableaux croisés dynamiques et Power Query. Les cellules sont typées : nombres,
 * dates Excel, VRAI/FAUX et pourcentages, jamais du texte qui ressemble à un nombre.
 *
 * Les lignes sont envoyées au fur et à mesure (générateur PHP) : la mémoire reste basse
 * même avec des centaines de milliers de lignes. Le texte est écrit en « chaîne en
 * ligne », jamais interprété comme une formule : un nom « =1+1 » reste du texte.
 *
 * Usage :
 *   $c = new ClasseurExcel(fopen('php://output', 'wb'));
 *   $c->feuilleTexte('Lisez-moi', [['Titre', ''], ['Clé', 'valeur']]);
 *   $c->feuille('Membres', 'Membres', [['ID', 'entier'], ["Nom", "texte", 18]], $lignes);
 *   $c->terminer();
 */
final class ClasseurExcel
{
    /** Excel s'arrête à 1 048 576 lignes, en-tête compris. */
    public const LIGNES_MAX = 1_048_575;

    public const TYPES = ['texte', 'entier', 'decimal', 'pourcentage', 'date', 'dateheure', 'booleen'];

    private const STYLE = [
        'entete' => 1, 'date' => 2, 'dateheure' => 3, 'entier' => 4, 'decimal' => 5,
        'pourcentage' => 6, 'titre' => 7, 'enveloppe' => 8, 'gras' => 9,
    ];

    private const LARGEUR_DEFAUT = [
        'texte' => 22, 'entier' => 12, 'decimal' => 13, 'pourcentage' => 12,
        'date' => 12, 'dateheure' => 17, 'booleen' => 10,
    ];

    private const NS = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';

    private const NS_R = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';

    private ZipEnFlux $zip;

    private array $feuilles = [];

    private int $tableaux = 0;

    private array $nomsTableaux = [];

    private DateTimeZone $utc;

    /** @param resource $sortie */
    public function __construct($sortie)
    {
        $this->zip = new ZipEnFlux($sortie);
        $this->utc = new DateTimeZone('UTC');
    }

    /**
     * Onglet de données présenté en tableau Excel.
     *
     * @param  string  $nom  nom de l'onglet (31 caractères max)
     * @param  string  $nomTableau  nom du tableau Excel : lettres, chiffres, « _ », sans espace
     * @param  array  $colonnes  [[libellé, type, largeur?], …] — type parmi self::TYPES
     * @param  iterable  $lignes  chaque ligne : liste de valeurs dans l'ordre des colonnes
     * @return array{lignes:int, tronque:bool}
     */
    public function feuille(string $nom, string $nomTableau, array $colonnes, iterable $lignes): array
    {
        if (! preg_match('/^[A-Za-z_][A-Za-z0-9_]{0,254}$/', $nomTableau) || isset($this->nomsTableaux[strtolower($nomTableau)])) {
            throw new InvalidArgumentException("Nom de tableau invalide ou déjà pris : {$nomTableau}");
        }
        $libelles = [];
        foreach ($colonnes as $i => $c) {
            if (! in_array($c[1] ?? null, self::TYPES, true)) {
                throw new InvalidArgumentException("Type inconnu pour la colonne {$i}.");
            }
            $libelle = $this->nettoyer(str_replace(["\r", "\n"], ' ', (string) $c[0]));
            if ($libelle === '' || isset($libelles[mb_strtolower($libelle)])) {
                throw new InvalidArgumentException("Libellé de colonne vide ou en double : « {$libelle} ».");
            }
            $libelles[mb_strtolower($libelle)] = true;
            $colonnes[$i] = [$libelle, $c[1], $c[2] ?? self::LARGEUR_DEFAUT[$c[1]]];
        }
        $this->nomsTableaux[strtolower($nomTableau)] = true;

        $index = count($this->feuilles) + 1;
        $idTableau = ++$this->tableaux;
        $n = count($colonnes);
        $derniere = self::lettre($n - 1);

        $this->zip->ouvrir("xl/worksheets/sheet{$index}.xml");
        $this->zip->ecrire($this->debutFeuille(array_column($colonnes, 2), true));

        $entete = '<row r="1">';
        foreach ($colonnes as $i => [$libelle]) {
            $entete .= '<c r="'.self::lettre($i).'1" s="'.self::STYLE['entete'].'" t="inlineStr"><is><t>'.$this->xml($libelle).'</t></is></c>';
        }
        $this->zip->ecrire($entete.'</row>');

        $ligne = 1;
        $tronque = false;
        $tampon = '';
        foreach ($lignes as $valeurs) {
            if ($ligne > self::LIGNES_MAX - 1) {
                $tronque = true;
                break;
            }
            $ligne++;
            $valeurs = array_values((array) $valeurs);
            $tampon .= '<row r="'.$ligne.'">';
            for ($i = 0; $i < $n; $i++) {
                $tampon .= $this->cellule(self::lettre($i).$ligne, $valeurs[$i] ?? null, $colonnes[$i][1]);
            }
            $tampon .= '</row>';
            if (strlen($tampon) > 65536) {
                $this->zip->ecrire($tampon);
                $tampon = '';
            }
        }
        $this->zip->ecrire($tampon);

        // Un tableau Excel doit couvrir au moins une ligne sous l'en-tête, même vide.
        $ref = "A1:{$derniere}".max(2, $ligne);
        $this->zip->ecrire('</sheetData><tableParts count="1"><tablePart r:id="rId1"/></tableParts></worksheet>');
        $this->zip->fermer();

        $this->zip->ajouter("xl/worksheets/_rels/sheet{$index}.xml.rels", $this->entete()
            .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            .'<Relationship Id="rId1" Type="'.self::NS_R.'/table" Target="../tables/table'.$idTableau.'.xml"/>'
            .'</Relationships>');

        $tableau = $this->entete()
            .'<table xmlns="'.self::NS.'" id="'.$idTableau.'" name="'.$nomTableau.'" displayName="'.$nomTableau.'" ref="'.$ref.'" totalsRowShown="0">'
            .'<autoFilter ref="'.$ref.'"/><tableColumns count="'.$n.'">';
        foreach ($colonnes as $i => [$libelle]) {
            $tableau .= '<tableColumn id="'.($i + 1).'" name="'.$this->xml($libelle).'"/>';
        }
        $tableau .= '</tableColumns><tableStyleInfo name="TableStyleMedium2" showFirstColumn="0" showLastColumn="0" showRowStripes="1" showColumnStripes="0"/></table>';
        $this->zip->ajouter("xl/tables/table{$idTableau}.xml", $tableau);

        $this->feuilles[] = ['nom' => $this->nomOnglet($nom), 'tableau' => $idTableau];

        return ['lignes' => $ligne - 1, 'tronque' => $tronque];
    }

    /**
     * Onglet de texte libre (page « Lisez-moi ») : deux colonnes, sans tableau.
     * Chaque ligne : [colonne A, colonne B, style?] avec style « titre », « gras » ou null.
     */
    public function feuilleTexte(string $nom, array $lignes, array $largeurs = [28, 100]): void
    {
        $index = count($this->feuilles) + 1;
        $this->zip->ouvrir("xl/worksheets/sheet{$index}.xml");
        $this->zip->ecrire($this->debutFeuille($largeurs, false));
        $r = 0;
        $xml = '';
        foreach ($lignes as $l) {
            $r++;
            $style = $l[2] ?? null;
            $xml .= '<row r="'.$r.'">';
            foreach ([0, 1] as $i) {
                $v = $l[$i] ?? '';
                if ($v === '' || $v === null) {
                    continue;
                }
                $s = match (true) {
                    $style === 'titre' && $i === 0 => self::STYLE['titre'],
                    $style === 'gras' || $i === 0 => self::STYLE['gras'],
                    default => self::STYLE['enveloppe'],
                };
                $xml .= is_int($v) || is_float($v)
                    ? '<c r="'.self::lettre($i).$r.'" s="'.self::STYLE['entier'].'"><v>'.$v.'</v></c>'
                    : '<c r="'.self::lettre($i).$r.'" s="'.$s.'" t="inlineStr"><is><t xml:space="preserve">'.$this->xml((string) $v).'</t></is></c>';
            }
            $xml .= '</row>';
        }
        $this->zip->ecrire($xml.'</sheetData></worksheet>');
        $this->zip->fermer();
        $this->feuilles[] = ['nom' => $this->nomOnglet($nom), 'tableau' => null];
    }

    /** Écrit les parties communes (classeur, styles, types) et ferme l'archive. */
    public function terminer(): void
    {
        if ($this->feuilles === []) {
            throw new RuntimeException('Un classeur doit contenir au moins un onglet.');
        }

        $types = $this->entete().'<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            .'<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            .'<Default Extension="xml" ContentType="application/xml"/>'
            .'<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
            .'<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
            .'<Override PartName="/docProps/core.xml" ContentType="application/vnd.openxmlformats-package.core-properties+xml"/>'
            .'<Override PartName="/docProps/app.xml" ContentType="application/vnd.openxmlformats-officedocument.extended-properties+xml"/>';
        $feuillesXml = '';
        $relsXml = '';
        foreach ($this->feuilles as $i => $f) {
            $n = $i + 1;
            $types .= '<Override PartName="/xl/worksheets/sheet'.$n.'.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>';
            if ($f['tableau'] !== null) {
                $types .= '<Override PartName="/xl/tables/table'.$f['tableau'].'.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.table+xml"/>';
            }
            $feuillesXml .= '<sheet name="'.$this->xml($f['nom']).'" sheetId="'.$n.'" r:id="rId'.$n.'"/>';
            $relsXml .= '<Relationship Id="rId'.$n.'" Type="'.self::NS_R.'/worksheet" Target="worksheets/sheet'.$n.'.xml"/>';
        }
        $types .= '</Types>';
        $nbFeuilles = count($this->feuilles);

        $this->zip->ajouter('[Content_Types].xml', $types);
        $this->zip->ajouter('_rels/.rels', $this->entete()
            .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            .'<Relationship Id="rId1" Type="'.self::NS_R.'/officeDocument" Target="xl/workbook.xml"/>'
            .'<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/package/2006/relationships/metadata/core-properties" Target="docProps/core.xml"/>'
            .'<Relationship Id="rId3" Type="'.self::NS_R.'/extended-properties" Target="docProps/app.xml"/>'
            .'</Relationships>');
        $this->zip->ajouter('xl/workbook.xml', $this->entete()
            .'<workbook xmlns="'.self::NS.'" xmlns:r="'.self::NS_R.'">'
            .'<bookViews><workbookView activeTab="0"/></bookViews>'
            .'<sheets>'.$feuillesXml.'</sheets></workbook>');
        $this->zip->ajouter('xl/_rels/workbook.xml.rels', $this->entete()
            .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'.$relsXml
            .'<Relationship Id="rId'.($nbFeuilles + 1).'" Type="'.self::NS_R.'/styles" Target="styles.xml"/>'
            .'</Relationships>');
        $this->zip->ajouter('xl/styles.xml', $this->styles());

        $maintenant = gmdate('Y-m-d\TH:i:s\Z');
        $this->zip->ajouter('docProps/core.xml', $this->entete()
            .'<cp:coreProperties xmlns:cp="http://schemas.openxmlformats.org/package/2006/metadata/core-properties" xmlns:dc="http://purl.org/dc/elements/1.1/" xmlns:dcterms="http://purl.org/dc/terms/" xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance">'
            .'<dc:creator>Soldier</dc:creator>'
            .'<dcterms:created xsi:type="dcterms:W3CDTF">'.$maintenant.'</dcterms:created>'
            .'<dcterms:modified xsi:type="dcterms:W3CDTF">'.$maintenant.'</dcterms:modified>'
            .'</cp:coreProperties>');
        $this->zip->ajouter('docProps/app.xml', $this->entete()
            .'<Properties xmlns="http://schemas.openxmlformats.org/officeDocument/2006/extended-properties"><Application>Soldier</Application></Properties>');

        $this->zip->terminer();
    }

    // ── Cellules ──────────────────────────────────────────────────────────────

    private function cellule(string $ref, mixed $v, string $type): string
    {
        if ($v === null || $v === '') {
            return '';
        }
        switch ($type) {
            case 'entier':
            case 'decimal':
            case 'pourcentage':
                if (! is_numeric($v)) {
                    break;
                }
                $nombre = $type === 'entier' ? (string) (int) round((float) $v) : $this->nombre((float) $v);

                return '<c r="'.$ref.'" s="'.self::STYLE[$type].'"><v>'.$nombre.'</v></c>';
            case 'date':
            case 'dateheure':
                $serie = $this->serieExcel($v);
                if ($serie === null) {
                    break;
                }
                if ($type === 'date') {
                    $serie = floor($serie);
                }

                return '<c r="'.$ref.'" s="'.self::STYLE[$type].'"><v>'.$this->nombre($serie).'</v></c>';
            case 'booleen':
                $b = is_string($v) ? in_array(strtolower($v), ['1', 't', 'true', 'oui', 'vrai'], true) : (bool) $v;

                return '<c r="'.$ref.'" t="b"><v>'.($b ? 1 : 0).'</v></c>';
        }

        return '<c r="'.$ref.'" t="inlineStr"><is><t xml:space="preserve">'.$this->xml((string) $v).'</t></is></c>';
    }

    /**
     * Date → numéro de série Excel (jours depuis le 1900-01-00, système Windows).
     * Les dates de la base sont l'heure de l’administration, sans fuseau : on garde l'heure
     * affichée telle quelle (aucune conversion), c'est ce qu'Excel attend.
     */
    private function serieExcel(mixed $v): ?float
    {
        if ($v instanceof DateTimeInterface) {
            $v = $v->format('Y-m-d H:i:s');
        }
        if (! is_string($v) || ! preg_match('/^(\d{4}-\d{2}-\d{2})(?:[ T](\d{2}:\d{2}(?::\d{2})?))?/', $v, $m)) {
            return null;
        }
        $d = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $m[1].' '.(isset($m[2]) && $m[2] !== '' ? str_pad($m[2], 8, ':00') : '00:00:00'), $this->utc);
        if ($d === false) {
            return null;
        }

        // Les fractions de seconde sont ignorées : inutiles pour l'analyse, gênantes dans les filtres.
        return $d->getTimestamp() / 86400 + 25569;
    }

    private function nombre(float $f): string
    {
        if (! is_finite($f)) {
            return '0';
        }
        $s = rtrim(rtrim(sprintf('%.10F', $f), '0'), '.');

        return $s === '-0' || $s === '' ? '0' : $s;
    }

    // ── Gabarits ──────────────────────────────────────────────────────────────

    private function debutFeuille(array $largeurs, bool $figerEntete): string
    {
        $xml = $this->entete().'<worksheet xmlns="'.self::NS.'" xmlns:r="'.self::NS_R.'">'
            .'<sheetViews><sheetView workbookViewId="0"'.(count($this->feuilles) === 0 ? ' tabSelected="1"' : '').'>';
        if ($figerEntete) {
            $xml .= '<pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/>'
                .'<selection pane="bottomLeft" activeCell="A2" sqref="A2"/>';
        }
        $xml .= '</sheetView></sheetViews><sheetFormatPr defaultRowHeight="15"/><cols>';
        foreach (array_values($largeurs) as $i => $l) {
            $xml .= '<col min="'.($i + 1).'" max="'.($i + 1).'" width="'.(float) $l.'" customWidth="1"/>';
        }

        return $xml.'</cols><sheetData>';
    }

    private function styles(): string
    {
        // Ordre des cellXfs = valeurs de self::STYLE.
        return $this->entete().'<styleSheet xmlns="'.self::NS.'">'
            .'<numFmts count="2"><numFmt numFmtId="164" formatCode="yyyy-mm-dd"/><numFmt numFmtId="165" formatCode="yyyy-mm-dd hh:mm"/></numFmts>'
            .'<fonts count="3">'
            .'<font><sz val="11"/><name val="Calibri"/><family val="2"/></font>'
            .'<font><b/><sz val="11"/><name val="Calibri"/><family val="2"/></font>'
            .'<font><b/><sz val="14"/><name val="Calibri"/><family val="2"/></font>'
            .'</fonts>'
            .'<fills count="2"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill></fills>'
            .'<borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders>'
            .'<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
            .'<cellXfs count="10">'
            .'<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'
            .'<xf numFmtId="0" fontId="1" fillId="0" borderId="0" xfId="0" applyFont="1"/>'
            .'<xf numFmtId="164" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/>'
            .'<xf numFmtId="165" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/>'
            .'<xf numFmtId="3" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/>'
            .'<xf numFmtId="4" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/>'
            .'<xf numFmtId="10" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/>'
            .'<xf numFmtId="0" fontId="2" fillId="0" borderId="0" xfId="0" applyFont="1"/>'
            .'<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0" applyAlignment="1"><alignment vertical="top" wrapText="1"/></xf>'
            .'<xf numFmtId="0" fontId="1" fillId="0" borderId="0" xfId="0" applyFont="1" applyAlignment="1"><alignment vertical="top"/></xf>'
            .'</cellXfs>'
            .'<cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles>'
            .'</styleSheet>';
    }

    private function entete(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'."\n";
    }

    /** Noms d'onglet : 31 caractères, sans « : \ / ? * [ ] », uniques. */
    private function nomOnglet(string $nom): string
    {
        $nom = mb_substr(trim(str_replace([':', '\\', '/', '?', '*', '[', ']'], ' ', $nom)), 0, 31) ?: 'Feuille';
        $base = $nom;
        $i = 2;
        while (in_array(mb_strtolower($nom), array_map('mb_strtolower', array_column($this->feuilles, 'nom')), true)) {
            $nom = mb_substr($base, 0, 28).' '.$i++;
        }

        return $nom;
    }

    /** Retire les caractères interdits en XML 1.0 (caractères de contrôle, UTF-8 invalide). */
    private function nettoyer(string $s): string
    {
        if (! mb_check_encoding($s, 'UTF-8')) {
            $s = mb_convert_encoding($s, 'UTF-8', 'UTF-8');
        }

        return preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', '', $s) ?? '';
    }

    private function xml(string $s): string
    {
        return htmlspecialchars($this->nettoyer($s), ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }

    /** 0 → A, 25 → Z, 26 → AA… */
    public static function lettre(int $i): string
    {
        $l = '';
        for ($i++; $i > 0; $i = intdiv($i - 1, 26)) {
            $l = chr(65 + ($i - 1) % 26).$l;
        }

        return $l;
    }
}
