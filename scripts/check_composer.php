<?php
// scripts/check_composer.php - Validate composer.json is parseable JSON.
// Run in container: docker compose exec app php /var/www/html/scripts/check_composer.php

declare(strict_types=1);

$path = '/var/www/html/composer.json';
if (!is_file($path)) {
    fwrite(STDERR, "MISSING: composer.json" . PHP_EOL);
    exit(1);
}

$raw = file_get_contents($path);
if (substr($raw, 0, 3) === "\xEF\xBB\xBF") {
    fwrite(STDERR, "BOM detected in composer.json" . PHP_EOL);
    exit(1);
}

$decoded = json_decode($raw, true);
if (json_last_error() !== JSON_ERROR_NONE) {
    fwrite(STDERR, "composer.json is NOT valid JSON: " . json_last_error_msg() . PHP_EOL);
    exit(1);
}

echo "composer.json OK (" . strlen($raw) . " bytes, JSON valid)" . PHP_EOL;
echo "name: " . ($decoded['name'] ?? '(none)') . PHP_EOL;
echo "require.php: " . ($decoded['require']['php'] ?? '(none)') . PHP_EOL;
echo "autoload.psr-4: " . json_encode($decoded['autoload']['psr-4'] ?? new stdClass()) . PHP_EOL;
exit(0);