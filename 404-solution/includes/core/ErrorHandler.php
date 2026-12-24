<?php

if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    require_once dirname(__DIR__) . '/root-boot/PluginClassLoader.php';
    ABJ404_Solution_PluginClassLoader::attachToReleasedRequest();
}

/**
 * KD-565: released-caller stub for the retired plugin-wide error handler.
 *
 * Release 4.4.2 armed the plugin's fatal handling with one statement in Loader.php (line 81),
 * ABJ404_Solution_ErrorHandler::init(), read the boot resource snapshot for its diagnostics through
 * ABJ404_Solution_ErrorHandler::bootResourceSnapshot() (the phase timeline, the checkpoint records and the time-limit
 * evidence), and freed its out-of-memory reserve through ABJ404_Solution_ErrorHandler::releaseReservedMemory() (the
 * fatal processor). The current build retired the class: the shared runtime's capture job owns the PHP error handler and
 * the shutdown registration, and the current Loader.php arms the plugin's own three parts directly. A request that
 * booted on 4.4.2 and reaches line 81 after the plugin files were swapped would end on the missing class, the plugin's
 * own catch would end the request, and the visitor would meet a 404 where the release would have redirected.
 *
 * So the class stays, and it does what the current Loader.php does at that point. init() first boots the shared runtime,
 * as the current entry point does before Loader.php: release 4.4.2 shipped no shared bundle, so a request that booted on
 * it has not loaded one, and the boot snapshot below reads process usage through that bundle. (The fatal observer asks for
 * the runtime itself, so it would boot it later; the snapshot is taken before that and would record nothing.) The accessors answer from the current
 * owners. The out-of-memory reserve was retired with the handler that held it (05650cd9e) and the current build holds
 * none, so releasing it has nothing to release and the stub does not allocate one: a straddled request gets the current
 * build's fatal handling, not 4.4.2's. The class installs no PHP error handler and registers no shutdown function of its
 * own, and its three methods are the whole surface a released caller uses.
 *
 * Delete with 4.4.2 update support.
 */
// allow-no-test-found: released-caller stub, covered by tests/PluginUpdateReleasedErrorHandlerTest.php through a child process that runs the released statements (it needs a real shutdown phase).
final class ABJ404_Solution_ErrorHandler {

    /**
     * What the current Loader.php does where the released Loader.php called this.
     *
     * @return void
     */
    public static function init(): void {
        ABJ404_Solution_SharedRuntime::get();
        ABJ404_Solution_BootResourceSnapshot::recordAtBoot();
        ABJ404_Solution_RuntimePresence::register();
        ABJ404_Solution_SharedCapture::onFatal(array('ABJ404_Solution_FatalErrorProcessor', 'observe'));
    }

    /**
     * The boot snapshot the released diagnostics read.
     *
     * @return array{usage: array<string,mixed>|null, wall: float|null}
     */
    public static function bootResourceSnapshot(): array {
        return ABJ404_Solution_BootResourceSnapshot::read();
    }

    /**
     * The released fatal processor frees the reserve its handler held before it renders a fallback. The current build holds
     * no reserve, so there is nothing to release.
     *
     * @return void
     */
    public static function releaseReservedMemory(): void {
    }
}

if (function_exists('abj404_autoloader_classmap_stamp')) {
    ABJ404_Solution_PluginClassLoader::publishReleasedNames(ABJ404_Solution_ErrorHandler::class);
}
