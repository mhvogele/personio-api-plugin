<?php

/**
 * Einheitliche Fehlermeldung zur Wiederverwendung.
 *
 * @return string
 */
if (!function_exists('standard_error_message')) {
    function standard_error_message(): string {
        // Rufe Stack-Trace ab, um Datei und Zeile des Aufrufs zu ermitteln
        $backtrace = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 1);
        $file = isset($backtrace[0]['file']) ? basename($backtrace[0]['file']) : 'unbekannt';
        $line = isset($backtrace[0]['line']) ? $backtrace[0]['line'] : '??';

        return 'Auslesen der Links fehlgeschlagen in <strong>' . $file . '</strong> (Zeile ' . $line . ').<br>'
             . 'Bitte im Jobportal <a href="https://jobs.geiss-gmbh.de" target="_blank">jobs.geiss-gmbh.de</a> nachschauen.';
    }
}

/**
 * Einheitliche DEBUG Meldung zur Wiederverwendung.
 *
 * @return string
 */
if (!function_exists('standard_debugr_message')) {
    function standard_debug_message(): string {
        
        return 'Der Bewerber, die Bewerberin hat keine Dokumente hochgeladen.';
    }
}

/**
 * Sendet hochgeladene Dateien nacheinander an eine API und
 * gibt die erhaltenen Dokumenten‑IDs als kommaseparierten String zurück.
 *
 * @param callable $get_field_value Callback zum Holen der Feldwerte (z. B. Record‑Getter).
 * @param string   $field_id        Die ID des Upload‑Feldes im Formular.
 * @return string  Dokumenten‑IDs oder standardisierte Fehlermeldung.
 */
if (!function_exists('post_files_and_return_document_id')) {
    function post_files_and_return_document_id(callable $get_field_value, string $field_id = 'fileupload'): string {
        try {
            $fileUploads = $get_field_value($field_id);

            if (empty($fileUploads)) {
                return standard_debug_message();
            }

            // Normalisiere zu Array
            if (!is_array($fileUploads)) {
                $fileUploads = (strpos($fileUploads, ',') !== false)
                    ? array_map('trim', explode(',', $fileUploads))
                    : [$fileUploads];
            }

            // Schritt 1: Validierte URLs erzeugen
            $urls = array_filter(array_map(function ($file) {
                if (filter_var($file, FILTER_VALIDATE_URL)) {
                    return $file;
                }

                if (is_numeric($file)) {
                    return wp_get_attachment_url($file) ?: null;
                }

                $upload_dir = wp_upload_dir();
                return $upload_dir['baseurl'] . '/' . ltrim($file, '/');
            }, $fileUploads));

            if (empty($urls)) {
                return standard_error_message();
            }

            personio_log("01: URLS Array ready for post-request:\n" . json_encode($urls));

            // Schritt 2: API‑Calls durchführen
            $apiUrl    = 'https://api.personio.de/v1/recruiting/applications/documents';
            $apiToken  = 'Bearer 6cc1cee45e870bc98804';
            $companyId = '252924';

            $documentIds = [];
            foreach ($urls as $url) {
                $localPath = convert_url_to_local_path($url);
                if (!file_exists($localPath)) {
                    personio_log("Datei nicht gefunden: $localPath");
                    continue;
                }

                $id = send_file_to_api_and_get_document_id($localPath, $apiUrl, $apiToken, $companyId);
                if ($id !== null) {
                    personio_log("03: Adding ID's to the documentIds Array" . $id);  
                    $documentIds[] = $id;
                }
                
            }
            personio_log("04: Array is completed" . print_r($documentIds, true));

            if (empty($documentIds)) {
                 personio_log("❌ Rückgabe abgebrochen – documentIds ist leer oder enthält nur falsy Werte.");
                 return standard_error_message();
            }
            personio_log("Method will return retrieved document id's to post_application.php" . implode(',', $documentIds));
            return implode(',', $documentIds);

        } catch (Throwable $e) {
            personio_log("[PersonioAPI] ⚠️ Fehler beim Dateiupload/API‑Call: " . $e->getMessage());
            return standard_error_message();
        }
    }
}

/**
 * Hilfsfunktion: Wandelt eine URL in einen lokalen Pfad um (gilt nur für uploads‑Ordner).
 *
 * @param string $url
 * @return string
 */
if (!function_exists('convert_url_to_local_path')) {
    function convert_url_to_local_path(string $url): string {
        $upload_dir = wp_upload_dir();
        $baseurl = $upload_dir['baseurl'];
        $basedir = $upload_dir['basedir'];

        // Nur wenn die URL Teil des Upload-Verzeichnisses ist
        if (strpos($url, $baseurl) === 0) {
            return $basedir . str_replace($baseurl, '', $url);
        }

        return $url; // Fallback: gib URL zurück, vielleicht ist sie doch lokal
    }
}

/**
 * Führt einen HTTP POST mit multipart/form-data zum Personio API Endpoint aus
 * und gibt die Dokumenten‑ID bei Erfolg zurück.
 *
 * @param string $localFilePath Der absolute Pfad zur lokalen Datei
 * @param string $apiUrl        Der API Endpoint
 * @param string $apiToken      Bearer Token für die Authentifizierung
 * @param string $companyId     Die Company-ID für Personio
 * @return string|null          Die erhaltene Dokumenten‑ID oder null bei Fehler
 */
if (!function_exists('send_file_to_api_and_get_document_id')) {
    function send_file_to_api_and_get_document_id(string $localFilePath, string $apiUrl, string $apiToken, string $companyId): ?string {
        $fileName = basename($localFilePath);
        $mimeType = mime_content_type($localFilePath);

        $post_data = [
            'file' => curl_file_create($localFilePath, $mimeType, $fileName),
        ];

        $headers = [
            "Accept: application/json",
            "Content-Type: multipart/form-data",
            "x-company-id: {$companyId}",
            "Authorization: {$apiToken}",
        ];

        $ch = curl_init($apiUrl);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_POST, 1);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $post_data);
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);

        $response = curl_exec($ch);

        if ($response === false) {
            personio_log("cURL Fehler: " . curl_error($ch));
            curl_close($ch);
            return null;
        }

        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($httpCode !== 200) {
            personio_log("API‑Antwort Fehler: HTTP $httpCode\n$response");
            return null;
        }

        $json = json_decode($response, true);
        personio_log("✅ 02: The Document call was successfull. Received Document ID: \n" . json_encode($response));
        return $json['uuid'] ?? null;
    }
}
