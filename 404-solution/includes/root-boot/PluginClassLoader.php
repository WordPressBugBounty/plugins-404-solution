<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Load plugin types from the classmap and join either spelling of a released type to one declaration.
 *
 * The 4.4.2 and 4.4.3 loader can require a new file from its cached map without revisiting boot.
 * Those files attach this loader before linking declarations and publish their old names before returning.
 * Fresh requests use the callback already registered in 404-solution.php.
 */
final class ABJ404_Solution_PluginClassLoader {
    private const PREFIX = 'ABJ404_Solution';
    private const LEGACY_PREFIX = 'ABJ_404_Solution';

    public static function canonicalName(string $name): string {
        return strncasecmp($name, self::LEGACY_PREFIX, strlen(self::LEGACY_PREFIX)) === 0
            ? self::PREFIX . substr($name, strlen(self::LEGACY_PREFIX)) : $name;
    }

    public static function legacyName(string $name): string {
        return self::LEGACY_PREFIX . substr($name, strlen(self::PREFIX));
    }

    /**
     * @param array<string, string> $map
     * @return array<string, string>
     */
    public static function addReleasedMapKeys(array $map): array {
        foreach ($map as $name => $file) {
            if (strncmp($name, self::PREFIX, strlen(self::PREFIX)) === 0) {
                $map[self::legacyName($name)] = $file;
            }
        }
        return $map;
    }

    public static function attachToReleasedRequest(): void {
        static $attached = false;
        if ($attached) {
            return;
        }
        $attached = true;
        spl_autoload_register([self::class, 'load'], true, true);
        // instanceof and some type checks do not invoke the autoloader.
        foreach (array_merge(get_declared_classes(), get_declared_interfaces(), get_declared_traits()) as $name) {
            $canonical = self::canonicalName($name);
            if ($canonical !== $name && !self::isDeclared($canonical)) {
                class_alias($name, $canonical, false);
            }
        }
        self::publishReleasedNames(self::class);
    }

    public static function publishReleasedNames(string ...$names): void {
        foreach ($names as $name) {
            $legacy = self::legacyName($name);
            if (self::isDeclared($name) && !self::isDeclared($legacy)) {
                class_alias($name, $legacy, false);
            }
        }
    }

    public static function load(string $class): void {
        $canonical = self::canonicalName($class);
        if (strncasecmp($canonical, self::PREFIX, strlen(self::PREFIX)) !== 0) {
            return;
        }
        $legacy = self::legacyName($canonical);
        if (self::isDeclared($legacy) && !self::isDeclared($canonical)) {
            class_alias($legacy, $canonical, false);
        }
        if (!self::isDeclared($canonical)) {
            self::loadMappedType($canonical);
        }
        if ($canonical !== $class) {
            self::publishReleasedNames($canonical);
        }
    }

    private static function isDeclared(string $name): bool {
        return class_exists($name, false) || interface_exists($name, false) || trait_exists($name, false);
    }

    private static function loadMappedType(string $class): void {
        // some people were having issues with possibly parent classes not being loaded before their children.
        $childParentMap = [
            'ABJ404_Solution_MbStringAdapterMb' => 'ABJ404_Solution_MbStringAdapter',
            'ABJ404_Solution_MbStringAdapterPreg' => 'ABJ404_Solution_MbStringAdapter',
            'ABJ404_Solution_RegexHelperMb' => 'ABJ404_Solution_RegexHelper',
            'ABJ404_Solution_RegexHelperPreg' => 'ABJ404_Solution_RegexHelper',
        ];

        // Use a deterministic classmap to avoid runtime glob() scans on real sites.
        /** @var array<string, string>|null $abj404_autoLoaderClassMap */
        static $abj404_autoLoaderClassMap = null;
        /** @var array<string, array<int, string>>|null $traitDependencies */
        static $traitDependencies = null;

        if ($abj404_autoLoaderClassMap === null) {
            $loadedClassMap = abj404_autoloader_read_classmap(dirname(__DIR__) . '/classmap.php');
            if ($loadedClassMap === array()) {
                return;
            }
            $abj404_autoLoaderClassMap = $loadedClassMap;
        }

        if (!array_key_exists($class, $abj404_autoLoaderClassMap)) {
            return;
        }

        // Composition dependency pre-check: parent facade classes depend on files
        // being present before they are loaded. Verify those files exist first so
        // a corrupt install can surface a degraded admin page instead of a fatal.
        // The class->collaborators map is DATA, loaded from an external file.
        if ($traitDependencies === null) {
            $mapDataFile = dirname(__DIR__) . '/data/autoloader-trait-dependencies.php';
            $traitDependencyClasses = file_exists($mapDataFile) ? require $mapDataFile : array();
            if (!is_array($traitDependencyClasses)) {
                $traitDependencyClasses = array();
            }
            $traitDependencies = array();
            foreach ($traitDependencyClasses as $hostClass => $dependencyClasses) {
                $traitDependencies[$hostClass] = array();
                if (!is_array($dependencyClasses)) {
                    continue;
                }
                foreach ($dependencyClasses as $dependencyClass) {
                    if (is_string($dependencyClass) && isset($abj404_autoLoaderClassMap[$dependencyClass])) {
                        $traitDependencies[$hostClass][] = $abj404_autoLoaderClassMap[$dependencyClass];
                    }
                }
            }
        }

        if (isset($traitDependencies[$class])) {
            foreach ($traitDependencies[$class] as $dependencyFile) {
                if (!file_exists($dependencyFile)) {
                    abj404_record_missing_file($dependencyFile);
                    // Don't load the parent class: the compile-time fatal is uncatchable.
                    return;
                }
            }
        }

        // Ensure the parent class is loaded first.
        if (array_key_exists($class, $childParentMap)) {
            $parentClass = $childParentMap[$class];
            if (!self::isDeclared($parentClass) && array_key_exists($parentClass, $abj404_autoLoaderClassMap)) {
                $parentFile = $abj404_autoLoaderClassMap[$parentClass];
                if (!file_exists($parentFile)) {
                    abj404_record_missing_file($parentFile);
                    return;
                }
                // include, not require: a file removed since the check above must not be an uncatchable fatal.
                include_once $parentFile;
            }
        }

        $classFile = $abj404_autoLoaderClassMap[$class];
        if (!file_exists($classFile)) {
            abj404_record_missing_file($classFile);
            return;
        }

        include_once $classFile;
    }
}
