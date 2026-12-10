<?php

declare(strict_types=1);

/**
 * Test bootstrap.
 *
 * The integration suite migrates the REAL `database/tenant-template` into a
 * throwaway database and drives the REAL database adapter against it. A fake
 * DatabasePort would hide the two things most worth knowing — whether the SQL
 * is valid on the driver in front of it, and whether the columns the code names
 * actually exist.
 *
 * There is no `composer install` step on purpose: the only sibling this suite
 * needs is the Database plugin, which is already on disk, and resolving it as a
 * Composer package means reading a composer.json off every branch and tag of
 * the repository to arrive at a directory three centimetres away.
 *
 * A plugin is looked for in three places, in order:
 *
 *   1. beside this one as a PROJECT plugin        <parent>/<Folder>
 *   2. beside this one as a CHECKOUT              <parent>/hkm-plugin-<slug>
 *   3. in the plugin store, newest version first  ~/.cache/hkm/plugin-store/<Folder>/*
 *
 * so the same file works from a bare clone, from a project's plugins/ directory
 * and from an installed release.
 */
$kernel = getenv('HKM_KERNEL_PATH') ?: '/Users/user/Documents/HKMCODE/PHP';

if (!is_file($kernel . '/vendor/autoload.php')) {
    fwrite(STDERR, "The kernel was not found at {$kernel}.\nSet HKM_KERNEL_PATH to a built kernel checkout.\n");
    exit(1);
}

require_once $kernel . '/vendor/autoload.php';

if (is_file($kernel . '/src/Kernel/Support/helpers.php')) {
    require_once $kernel . '/src/Kernel/Support/helpers.php';
}

$self   = dirname(__DIR__);
$beside = dirname($self);

$locate = static function (string $folder) use ($beside): ?string {
    $slug = strtolower((string) preg_replace('/(?<!^)[A-Z]/', '-$0', $folder));

    foreach ([$beside . '/' . $folder, $beside . '/hkm-plugin-' . $slug] as $candidate) {
        if (is_dir($candidate)) {
            return $candidate;
        }
    }

    $versions = glob((string) getenv('HOME') . '/.cache/hkm/plugin-store/' . $folder . '/*', GLOB_ONLYDIR) ?: [];

    if ($versions !== []) {
        usort($versions, static fn(string $a, string $b): int => filemtime($b) <=> filemtime($a));

        return $versions[0];
    }

    return null;
};

$map = [
    'Tests\\Unit\\Plugins\\Hospital\\' => __DIR__ . '/',
    'Plugins\\Hospital\\'              => $self . '/',
];

$missing = [];

foreach (['Database'] as $folder) {
    $dir = $locate($folder);

    if ($dir === null) {
        $missing[] = $folder;
        continue;
    }

    $map['Plugins\\' . $folder . '\\'] = $dir . '/';
}

if ($missing !== []) {
    fwrite(STDERR, sprintf(
        "This suite needs these plugins checked out beside it, or installed:\n  %s\n",
        implode("\n  ", $missing),
    ));
    exit(1);
}

spl_autoload_register(static function (string $class) use ($map): void {
    foreach ($map as $prefix => $base) {
        if (!str_starts_with($class, $prefix)) {
            continue;
        }

        $file = $base . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';

        if (is_file($file)) {
            require_once $file;
        }

        return;
    }
});

// The hospital's own defaults, so a test does not depend on a developer's .env.
// Set in $_ENV because the kernel's env() reads $_ENV / $_SERVER first and
// never calls putenv().
foreach ([
    'HMS_BRANCH_CODE'   => 'RS',
    'HMS_TIMEZONE'      => 'Africa/Kampala',
    'HMS_HOSPITAL_NAME' => 'Red Sea Specialized Medical Service',
] as $key => $value) {
    $_ENV[$key] ??= $value;
    $_SERVER[$key] ??= $value;
}
