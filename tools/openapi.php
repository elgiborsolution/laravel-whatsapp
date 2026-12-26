<?php

/**
 * Generate docs/openapi.json for this package's HTTP routes with dedoc/scramble.
 *
 *   php tools/openapi.php            write docs/openapi.json   (composer openapi)
 *   php tools/openapi.php --check    exit 1 if docs/openapi.json is stale (composer openapi:check)
 *
 * Boots the package with Orchestra Testbench (providers from composer.json extra.laravel.providers),
 * documents only routes whose controller lives in the package namespace, adds bearer auth,
 * `x-permission` for `can:` middleware and `x-signature-header` for webhook routes, then strips
 * host-specific data and sorts keys so the output is byte-identical across PHP/Laravel versions.
 * Shared recipe: elgiborsolution OPENAPI_RECIPE.md. Only the KNOBS block is package-specific.
 */

use Dedoc\Scramble\Generator;
use Dedoc\Scramble\Scramble;
use Dedoc\Scramble\ScrambleServiceProvider;
use Dedoc\Scramble\SecurityDocumentation\MiddlewareAuthSecurityStrategy;
use Dedoc\Scramble\Support\Generator\Operation;
use Dedoc\Scramble\Support\Generator\Parameter;
use Dedoc\Scramble\Support\Generator\Schema;
use Dedoc\Scramble\Support\Generator\SecurityScheme;
use Dedoc\Scramble\Support\Generator\Types\StringType;
use Dedoc\Scramble\Support\RouteInfo;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Routing\Route;
use Illuminate\Support\Str;
use Orchestra\Testbench\Foundation\Application;

$root = dirname(__DIR__);
require $root.'/vendor/autoload.php';

// ---- KNOBS (package-specific) ---------------------------------------------------------------
$knobs = [
    // Service providers to boot (null = composer.json extra.laravel.providers).
    // laravel-support first: PackageRoutes/TenantResolver + its Scramble extension (envelope schemas).
    'providers' => [ElgiborSolution\Support\SupportServiceProvider::class, ESolution\WhatsApp\WhatsAppServiceProvider::class],
    // Config set before the provider boots: turn on every conditionally registered route and use
    // the production default middleware, so the spec describes the full, secure surface.
    'config' => [],
    // Extra URI prefixes to document (closure routes / controllers outside the package namespace).
    'paths' => [],
    // Abilities checked inside controllers/services (not `can:` middleware): 'METHOD uri' => ability.
    'abilities' => [],
    // Webhook routes: URI prefix => request header carrying the signature.
    'webhooks' => [],
    // Migrations to run on in-memory sqlite so Scramble can read model columns ([] = skip).
    'migrations' => [dirname(__DIR__).'/database/migrations'],
];
// ----------------------------------------------------------------------------------------------

$composer = json_decode(file_get_contents($root.'/composer.json'), true, flags: JSON_THROW_ON_ERROR);
$namespaces = array_keys($composer['autoload']['psr-4'] ?? []);

$app = Application::create(
    basePath: null,
    resolvingCallback: fn ($app) => $app->booting(fn () => $app['config']->set($knobs['config'] + [
        'app.name' => $composer['name'],
        'database.default' => 'testing', // in-memory sqlite: Scramble reads model columns
        'scramble.api_path' => ['include' => []], // keep full paths; route filter is below
        'scramble.servers' => [],
        'scramble.info.description' => $composer['description'] ?? '',
        'scramble.info.version' => majorVersion($root.'/CHANGELOG.md'),
        'scramble.security_strategy' => [MiddlewareAuthSecurityStrategy::class, [
            'scheme' => SecurityScheme::http('bearer')->as('bearerAuth'),
        ]],
    ])),
    options: ['extra' => [
        'dont-discover' => ['*'],
        'providers' => [...$knobs['providers'] ?? $composer['extra']['laravel']['providers'] ?? [], ScrambleServiceProvider::class],
    ]],
);
if ($paths = array_filter($knobs['migrations'], 'is_dir')) {
    $app->make(Kernel::class)->call('migrate', ['--path' => $paths, '--realpath' => true]);
}

Scramble::configure()
    ->routes(fn (Route $route) => Str::startsWith(ltrim((string) $route->getControllerClass(), '\\'), $namespaces)
        || ($knobs['paths'] && Str::startsWith($route->uri(), $knobs['paths'])))
    ->withOperationTransformers(function (Operation $operation, RouteInfo $routeInfo) use ($knobs) {
        // Controllers often start PHPDoc with "POST /api/x"; the path is already in the spec.
        $operation->summary = preg_replace('#^[A-Z]+ /\S*\s*#', '', (string) $operation->summary);
        $notes = [];
        $abilities = collect($routeInfo->route->gatherMiddleware())
            ->filter(fn ($m) => is_string($m) && str_starts_with($m, 'can:'))
            ->map(fn ($m) => explode(',', substr($m, 4))[0])
            ->push(...(array) ($knobs['abilities'][strtoupper($operation->method).' '.$routeInfo->route->uri()] ?? []))
            ->values()->all();
        if ($abilities) {
            $operation->setExtensionProperty('permission', count($abilities) === 1 ? $abilities[0] : $abilities);
            $notes[] = 'Requires permission: `'.implode('`, `', $abilities).'`.';
        }
        foreach ($knobs['webhooks'] as $prefix => $header) {
            if (Str::startsWith($routeInfo->route->uri(), $prefix)) {
                $operation->setExtensionProperty('signature-header', $header);
                $operation->addParameters([Parameter::make($header, 'header')->required(true)
                    ->setSchema(Schema::fromType(new StringType))]);
                $operation->security = [];
                $notes[] = "Webhook: unauthenticated, verified by the `{$header}` signature header.";
            }
        }
        if ($notes) {
            $operation->description = trim($operation->description."\n\n".implode("\n\n", $notes));
        }
    });

$spec = $app->make(Generator::class)(Scramble::getGeneratorConfig(Scramble::DEFAULT_API));
unset($spec['servers']);
$spec = sortKeys($spec);

$json = json_encode($spec, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n";
$out = $root.'/docs/openapi.json';
if (in_array('--check', $argv, true)) {
    if (@file_get_contents($out) !== $json) {
        fwrite(STDERR, "docs/openapi.json is out of date: run `composer openapi` and commit the result.\n");
        exit(1);
    }
    fwrite(STDERR, "docs/openapi.json is up to date.\n");
    exit(0);
}
@mkdir(dirname($out), 0777, true);
file_put_contents($out, $json);
fwrite(STDERR, "OpenAPI written to docs/openapi.json\n");

/** Recursively ksort maps (lists keep order) for stable output. */
function sortKeys(mixed $v): mixed
{
    if (! is_array($v)) {
        return $v;
    }
    $v = array_map('sortKeys', $v);
    if (! array_is_list($v)) {
        ksort($v, SORT_STRING);
    }

    return $v;
}

/** "N.x" from the first "## [N.y.z]" heading, so only major releases change the spec version. */
function majorVersion(string $changelog): string
{
    return preg_match('/^## \[(\d+)\./m', (string) @file_get_contents($changelog), $m) ? $m[1].'.x' : '0.x';
}
