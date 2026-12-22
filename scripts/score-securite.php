<?php

/*
 * Score de sécurité d'après la grille OWASP ASVS 5.0, niveaux 1 et 2.
 *
 *   php scripts/score-securite.php                       état actuel, et état avant le durcissement
 *   php scripts/score-securite.php resultats.xml [...]   vérifie en plus les attaques liées (JUnit)
 *
 * Avec des résultats, une exigence n'est conforme que si toutes ses attaques ont été
 * lancées et repoussées. Code de sortie 1 sous 90 %, ou si la grille se trompe.
 */

const SEUIL = 90.0;

$handle = fopen(__DIR__.'/../docs/securite/asvs-5.0.csv', 'r');
$header = fgetcsv($handle, escape: '');
$rows = [];
while ($line = fgetcsv($handle, escape: '')) {
    $rows[] = array_combine($header, $line);
}

$results = [];
foreach (array_slice($argv, 1) as $file) {
    foreach (simplexml_load_file($file)->xpath('//testcase') as $case) {
        // « test_injection_sql with data set #0 » et « test_injection_sql » : même attaque.
        $name = preg_replace('/^test_|\W.*$/s', '', (string) $case['name']);
        $passed = ! isset($case->failure) && ! isset($case->error) && ! isset($case->skipped);
        $results[$name] = ($results[$name] ?? true) && $passed;
    }
}

$mistakes = [];
if ($results !== []) {
    foreach ($rows as &$row) {
        foreach (array_filter(explode(' ', $row['attaques'])) as $attack) {
            if ($row['apres'] === 'C' && ! ($results[$attack] ?? false)) {
                $row['apres'] = 'N';
                $mistakes[] = "{$row['exigence']} : attaque « {$attack} » ".(isset($results[$attack]) ? 'réussie' : 'non lancée');
            }
        }
    }
    unset($row);
}

$score = function (string $column, ?string $level = null) use ($rows): array {
    $counts = ['C' => 0, 'N' => 0, 'NA' => 0, 'NV' => 0];
    foreach ($rows as $row) {
        if ($level === null || $row['niveau'] === $level) {
            $counts[$row[$column]]++;
        }
    }

    return [...$counts, 'score' => 100 * $counts['C'] / ($counts['C'] + $counts['N'])];
};

printf("%-22s %9s %13s %10s %13s %8s\n", '', 'conformes', 'non conformes', 'sans objet', 'invérifiables', 'score');
foreach (['avant' => 'Avant', 'apres' => 'Maintenant'] as $column => $title) {
    foreach ([null => 'niveaux 1 et 2', '1' => 'niveau 1', '2' => 'niveau 2'] as $level => $label) {
        $s = $score($column, $level === '' ? null : (string) $level);
        printf("%-22s %9d %13d %10d %13d %7.1f %%\n", "$title, $label", $s['C'], $s['N'], $s['NA'], $s['NV'], $s['score']);
    }
}

echo "\nNon conformes aujourd'hui :\n";
foreach ($rows as $row) {
    if ($row['apres'] === 'N') {
        echo "  {$row['exigence']}  {$row['preuve']}\n";
    }
}
if ($results !== []) {
    printf("\n%d attaques vérifiées, %d repoussées.\n", count($results), count(array_filter($results)));
}
foreach ($mistakes as $mistake) {
    echo "  ! $mistake\n";
}
exit($mistakes === [] && $score('apres')['score'] >= SEUIL ? 0 : 1);
