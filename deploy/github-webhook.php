<?php

/*
 * GitHub push webhook. Deploys DEPLOY_BRANCH when GitHub reports a push to it.
 *
 * Setup on the server (see deploy/README.md):
 *   - deploy/deploy.env holds APP_DIR, DEPLOY_BRANCH and DEPLOY_SECRET (not committed).
 *   - The GitHub webhook uses the same DEPLOY_SECRET, content type application/json,
 *     and sends only the "push" event.
 * Every request is checked with the HMAC-SHA256 signature before anything runs.
 */

declare(strict_types=1);

const ENV_FILE = __DIR__.'/deploy.env';
const LOCK_FILE = __DIR__.'/.deploy.lock';
const LOG_FILE = __DIR__.'/../storage/logs/deploy.log';

function respond(int $code, string $message): never
{
    http_response_code($code);
    header('Content-Type: text/plain; charset=utf-8');
    echo $message."\n";
    exit;
}

function log_line(string $message): void
{
    @file_put_contents(LOG_FILE, '['.date('c').'] '.$message."\n", FILE_APPEND | LOCK_EX);
}

function load_env(string $path): array
{
    if (! is_file($path)) {
        respond(500, 'deploy.env belum dibuat.');
    }
    $values = [];
    foreach (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        if (str_starts_with(trim($line), '#') || ! str_contains($line, '=')) {
            continue;
        }
        [$key, $value] = explode('=', $line, 2);
        $values[trim($key)] = trim($value, " \t\"'");
    }
    return $values;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    respond(405, 'Method not allowed.');
}

$env = load_env(ENV_FILE);
$secret = $env['DEPLOY_SECRET'] ?? '';
if (strlen($secret) < 32) {
    respond(500, 'DEPLOY_SECRET belum diatur atau terlalu pendek.');
}

$body = file_get_contents('php://input') ?: '';
$signature = $_SERVER['HTTP_X_HUB_SIGNATURE_256'] ?? '';
$expected = 'sha256='.hash_hmac('sha256', $body, $secret);
if (! hash_equals($expected, $signature)) {
    log_line('ditolak: signature tidak cocok dari '.($_SERVER['REMOTE_ADDR'] ?? '?'));
    respond(403, 'Signature tidak valid.');
}

$event = $_SERVER['HTTP_X_GITHUB_EVENT'] ?? '';
if ($event === 'ping') {
    respond(200, 'pong');
}
if ($event !== 'push') {
    respond(202, 'Event diabaikan: '.$event);
}

$payload = json_decode($body, true);
$branch = $env['DEPLOY_BRANCH'] ?? 'main';
if (! is_array($payload) || ($payload['ref'] ?? '') !== 'refs/heads/'.$branch) {
    respond(202, 'Push ke branch lain, tidak di-deploy.');
}

$appDir = $env['APP_DIR'] ?? '';
if ($appDir === '' || ! is_dir($appDir)) {
    respond(500, 'APP_DIR tidak valid.');
}

$lock = fopen(LOCK_FILE, 'c');
if (! $lock || ! flock($lock, LOCK_EX | LOCK_NB)) {
    respond(409, 'Deploy lain sedang berjalan.');
}
flock($lock, LOCK_UN);
fclose($lock);

$commit = substr((string) ($payload['after'] ?? ''), 0, 7);
$pusher = (string) ($payload['pusher']['name'] ?? 'github');
log_line("diterima: push {$commit} oleh {$pusher}, memulai deploy");

$envVars = array_merge($env, ['APP_DIR' => $appDir, 'DEPLOY_BRANCH' => $branch]);
$command = escapeshellarg(__DIR__.'/deploy.sh');
$runner = 'env '.implode(' ', array_map(
    fn ($k, $v) => escapeshellarg($k.'='.$v),
    array_keys($envVars),
    array_values($envVars),
)).' bash '.$command.' >> '.escapeshellarg(LOG_FILE).' 2>&1 &';
exec($runner);

respond(202, 'Deploy dimulai untuk '.$commit.'.');
