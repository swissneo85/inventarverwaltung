<?php
// Liest den JUnit-Bericht von PHPUnit und gibt jeden fehlgeschlagenen Test als
// GitHub-Annotation aus (::error). Annotationen sind im öffentlichen Repo auch
// ohne Anmeldung über die API lesbar, die Job-Logs nicht.

$file = $argv[1] ?? 'junit.xml';
if (!is_file($file)) {
    echo "::error title=Tests::Kein JUnit-Bericht gefunden ($file). Vermutlich ist schon composer install oder der Start von PHPUnit fehlgeschlagen.\n";
    exit(0);
}

$xml = simplexml_load_file($file);
$count = 0;
foreach ($xml->xpath('//testcase[failure or error]') as $case) {
    $node = $case->failure ?: $case->error;
    $message = trim((string) $node);
    $message = mb_substr($message, 0, 2000);
    $message = str_replace(['%', "\r", "\n"], ['%25', '%0D', '%0A'], $message);

    $title = str_replace([',', ':'], ' ', (string) $case['class']);
    $line = (int) ($case['line'] ?? 0);
    $path = (string) ($case['file'] ?? '');
    $path = preg_replace('#^.*?/backend/#', 'backend/', $path);

    echo "::error file={$path},line={$line},title={$title}::{$case['name']}: {$message}\n";
    $count++;
}

echo "$count fehlgeschlagene Tests gemeldet.\n";
