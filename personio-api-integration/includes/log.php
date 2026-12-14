<?php
// includes/log.php

function personio_log($message, $level = 'INFO') {
    $log_dir  = WP_CONTENT_DIR . '/logs';
    $log_file = $log_dir . '/personio-api.log';

    // Erstelle das logs-Verzeichnis, falls es nicht existiert
    if (!file_exists($log_dir)) {
        mkdir($log_dir, 0755, true);
    }

    // Ermittele Dateiname und Zeile des Aufrufs
    $trace = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 1);
    $file  = isset($trace[0]['file']) ? basename($trace[0]['file']) : 'unbekannt';
    $line  = isset($trace[0]['line']) ? $trace[0]['line'] : '??';

    $timestamp = date('Y-m-d H:i:s');
    $formatted = "[$timestamp][$level][$file:$line] $message" . PHP_EOL;

    file_put_contents($log_file, $formatted, FILE_APPEND);
}
