<?php
/**
 * candy-git-server Config example — load/inspect server configuration.
 *
 * Run: php examples/config.php
 */

declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';

use SugarCraft\GitServer\Config;

// --- Demo 1: defaults ---
echo "=== Default Config ===\n\n";

$config = Config::fromDefaults();

echo "Server name : {$config->name}\n";
echo "Data path   : {$config->dataPath}\n";
echo "Repos path  : {$config->reposPath()}\n";
echo "Git listen  : {$config->gitListenAddr}\n";
echo "LFS enabled : " . ($config->lfsEnabled ? 'yes' : 'no') . "\n";
echo "Log format  : {$config->logFormat}\n";

// --- Demo 2: YAML config file ---
echo "\n=== YAML Config File ===\n\n";

// 136: a fixed predictable /tmp name is a symlink-squat target (attacker
// pre-creates the path, the example's write lands through their link).
// tempnam() creates exclusively (0600) and never reuses.
$tmpFile = \tempnam(\sys_get_temp_dir(), 'candy-git-cfg-');
$yaml = <<<'YAML'
name: "My CandyGitServer"
log_format: "json"      # live: the HTTP access log renders each entry as text or json

git:
  listen_addr: ":9419"
  max_connections: 16

http:
  public_url: "http://localhost:8080"

lfs:
  enabled: true
YAML;
// GS-004 deleted the dead keys this example used to demo (ssh.*,
// http.listen_addr, lfs.ssh_enabled): a leftover entry is now silently
// ignored, exactly like a db: block — Config has no database concept
// (the README Configuration table is the key census).

\file_put_contents($tmpFile, $yaml);

try {
    $cfg = Config::load($tmpFile);
    echo "Loaded config: {$cfg->name}\n";
    echo "Git listen   : {$cfg->gitListenAddr}\n";
    echo "HTTP pub URL : {$cfg->httpPublicUrl}\n";
    echo "LFS enabled  : " . ($cfg->lfsEnabled ? 'enabled' : 'disabled') . "\n";
} catch (\Throwable $e) {
    echo "Error loading config: {$e->getMessage()}\n";
}

@unlink($tmpFile);

echo "\nDone.\n";
