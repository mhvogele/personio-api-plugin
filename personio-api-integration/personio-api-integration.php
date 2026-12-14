<?php
/*
Plugin Name: Personio API Integration
Description: API Token Handling und Admin-Statusseite für Personio API inklusive Jobliste.
Version: 1.1
Author: Meister
*/

define('PERSONIO_PLUGIN_PATH', plugin_dir_path(__FILE__));

// Modul-Dateien einbinden
require_once PERSONIO_PLUGIN_PATH . 'includes/log.php';
require_once PERSONIO_PLUGIN_PATH . 'includes/token-handler.php';
require_once PERSONIO_PLUGIN_PATH . 'includes/job-handler.php';
require_once PERSONIO_PLUGIN_PATH . 'includes/form-handler.php';
require_once PERSONIO_PLUGIN_PATH . 'includes/admin-page.php';
require_once PERSONIO_PLUGIN_PATH . 'includes/post-application.php';
require_once PERSONIO_PLUGIN_PATH . 'includes/document-handler.php';
require_once PERSONIO_PLUGIN_PATH . 'includes/form-tools.php';

