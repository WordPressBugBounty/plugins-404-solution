<?php

if (!defined('ABSPATH')) {
    exit;
}

// The root-boot helpers load this path before the autoloader exists. The read itself is declared beside the lean
// startup, which needs it on every request; it asks OptionShapeRead only for an abnormal cache answer.
require_once __DIR__ . '/OptionShapeRead.php';
require_once dirname(__DIR__) . '/core/LeanBootRegistrar.php';
