#!/bin/sh
set -eu
package_dir=$(CDPATH='' cd -- "$(dirname -- "$0")/.." && pwd)
host_dir=$(mktemp -d)
trap 'rm -rf -- "$host_dir"' EXIT
cd "$host_dir"
php -r '
$root = $argv[1];
$manifest = json_decode(file_get_contents($root."/composer.json"), true, flags: JSON_THROW_ON_ERROR);
$repositories = [];
foreach (["sample-tasks", "user-management", "platform-audit-laravel", "platform-contracts", "platform-hook-contracts"] as $name) {
    $repositories[] = [
        "type" => "path",
        "url" => dirname($root)."/".$name,
        "options" => ["versions" => ["vnrlabs/".$name => "1.x-dev"]],
    ];
}
echo json_encode([
    "name" => "example/sample-tasks-host",
    "repositories" => $repositories,
    "require" => ["laravel/framework" => "^13.0", "vnrlabs/sample-tasks" => "^1.0"],
    "require-dev" => $manifest["require-dev"],
    "minimum-stability" => "dev",
    "prefer-stable" => true,
], JSON_THROW_ON_ERROR);
' "$package_dir" > composer.json
composer install --no-interaction --no-progress
mkdir -p bootstrap/cache config
vendor/bin/phpunit --fail-on-risky --bootstrap vendor/autoload.php "$package_dir/tests"
