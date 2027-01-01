<?php
/** The earlier name of the attempt result, for a request that began before the plugin was updated. */

declare(strict_types=1);

namespace ABJ404_Solution_Vendor\Forethought\WpPluginShared\Sending;

/*
 * Releases up to Link Rot Repair 0.1.16 and 404 Solution 4.4.3 declared the class here. A request that holds their sending
 * classes loads this path after an update replaces the files. Its loader does not know the new path, so name it here.
 * No current code loads this file.
 */
require_once dirname(__DIR__) . '/AttemptResult.php';
class_alias(\ABJ404_Solution_Vendor\Forethought\WpPluginShared\AttemptResult::class, __NAMESPACE__ . '\\AttemptResult');
