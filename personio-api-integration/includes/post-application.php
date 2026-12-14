<?php
/**
 * Personio – Bewerbungen aus Elementor-Formularen an die Personio Recruiting API senden.
 *
 * Optionale Konfiguration in der wp-config.php (überschreibt die Werte im Code):
 *   define('PERSONIO_API_TOKEN', 'xxxxxxxx');   // optional, Fallback siehe personio_post_application()
 *   define('PERSONIO_COMPANY_ID', '252924');    // optional, Fallback siehe unten
 *   define('PERSONIO_DEBUG', true);             // optional: ausführliche Logs inkl. Formulardaten
 */

if (!defined('ABSPATH')) {
    exit;
}

const PERSONIO_APPLICATIONS_ENDPOINT = 'https://api.personio.de/v1/recruiting/applications';
const PERSONIO_RECRUITING_CHANNEL_ID = 250624;
const PERSONIO_PHASE                 = ['type' => 'custom', 'id' => '2412883'];

/* -------------------------------------------------------------------------
 * Logging-Helfer
 * ---------------------------------------------------------------------- */

/**
 * Ausführliche Logs nur bei PERSONIO_DEBUG = true (enthalten personenbezogene Daten).
 */
function personio_debug_log(string $message): void {
    if (defined('PERSONIO_DEBUG') && PERSONIO_DEBUG) {
        personio_log('[PersonioAPI][DEBUG] ' . $message);
    }
}

/**
 * Kurzer Request-Kontext für Logzeilen, damit zusammengehörige Einträge erkennbar sind.
 */
function personio_request_id(): string {
    static $id = null;
    if ($id === null) {
        $id = substr(md5(uniqid('', true)), 0, 8);
    }
    return $id;
}

function personio_info(string $message): void {
    personio_log('[PersonioAPI][' . personio_request_id() . '] ' . $message);
}

/**
 * E-Mail für Logs maskieren (DSGVO): max.mustermann@firma.de → ma***@firma.de
 */
function personio_mask_email(string $email): string {
    $parts = explode('@', $email, 2);
    if (count($parts) !== 2) {
        return '***';
    }
    return mb_substr($parts[0], 0, 2) . '***@' . $parts[1];
}

/* -------------------------------------------------------------------------
 * Hauptfunktion: Bewerbung an Personio senden
 * ---------------------------------------------------------------------- */

function personio_post_application($record) {
    $start = microtime(true);

    // --- Konfiguration ---
    $token     = defined('PERSONIO_API_TOKEN') ? PERSONIO_API_TOKEN : '6cc1cee45e870bc98804';
    $apiToken  = 'Bearer ' . $token;
    $companyId = defined('PERSONIO_COMPANY_ID') ? PERSONIO_COMPANY_ID : '252924';

    $form_name  = $record->get_form_settings('form_name');
    $raw_fields = $record->get('fields');

    personio_info("▶ Start Übertragung – Formular: '$form_name', Felder: " . count((array) $raw_fields));
    personio_debug_log('Raw fields: ' . json_encode($raw_fields, JSON_UNESCAPED_UNICODE));

    // --- Payload bauen ---
    $applicationData = build_application_data_from_record($record);

    if (empty($applicationData)) {
        personio_info('❌ Abbruch: Payload konnte nicht erstellt werden.');
        personio_notify_admin('Payload konnte nicht erstellt werden', $raw_fields);
        return false;
    }

    // --- Pflichtfelder validieren ---
    $missing = personio_validate_payload($applicationData);
    if (!empty($missing)) {
        personio_info('❌ Abbruch: Pflichtfelder fehlen/ungültig: ' . implode(', ', $missing) . ' – Bewerbung wurde NICHT an Personio gesendet.');
        personio_notify_admin('Pflichtfelder fehlen: ' . implode(', ', $missing), $raw_fields);
        return false;
    }

    $payload = json_encode($applicationData, JSON_UNESCAPED_UNICODE);
    if ($payload === false) {
        personio_info('❌ Abbruch: json_encode fehlgeschlagen – ' . json_last_error_msg());
        personio_notify_admin('JSON-Fehler: ' . json_last_error_msg(), $raw_fields);
        return false;
    }

    personio_info(sprintf(
        '→ Sende an Personio: job_position_id=%d, E-Mail=%s, Dateien=%d, Attribute=%d',
        $applicationData['job_position_id'],
        personio_mask_email((string) $applicationData['email']),
        isset($applicationData['files']) ? count($applicationData['files']) : 0,
        count($applicationData['attributes'])
    ));
    personio_debug_log("Payload:\n" . json_encode($applicationData, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

    // --- Request ---
    $ch = curl_init(PERSONIO_APPLICATIONS_ENDPOINT);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => $payload,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT        => 30,
        CURLOPT_HTTPHEADER     => [
            'Authorization: ' . $apiToken,
            'X-Company-ID: ' . $companyId,
            'Content-Type: application/json',
            'Accept: application/json',
        ],
    ]);

    $response = curl_exec($ch);
    $httpcode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $duration = round((microtime(true) - $start) * 1000);

    if (curl_errno($ch)) {
        $err = curl_error($ch);
        curl_close($ch);
        personio_info("❌ cURL-Fehler nach {$duration} ms: $err");
        personio_notify_admin('cURL-Fehler: ' . $err, $raw_fields);
        return false;
    }
    curl_close($ch);

    // --- Antwort auswerten ---
    switch (true) {
        case $httpcode === 200 || $httpcode === 201:
            personio_info("✅ Bewerbung erfolgreich erstellt (HTTP $httpcode, {$duration} ms).");
            personio_debug_log('Antwort: ' . $response);
            return true;

        case $httpcode === 401:
            personio_info("❌ HTTP 401: Ungültiger API-Token oder Company-ID ({$duration} ms).");
            break;

        case $httpcode === 403:
            personio_info("❌ HTTP 403: Token hat keine Berechtigung für Recruiting-Applications ({$duration} ms).");
            break;

        case $httpcode === 422 || $httpcode === 400:
            personio_info("⚠️ HTTP $httpcode: Personio hat den Payload abgelehnt ({$duration} ms): " . personio_shorten($response));
            break;

        case $httpcode === 429:
            personio_info("⚠️ HTTP 429: Rate-Limit erreicht ({$duration} ms).");
            break;

        case $httpcode >= 500:
            personio_info("⚠️ HTTP $httpcode: Serverfehler bei Personio ({$duration} ms): " . personio_shorten($response));
            break;

        default:
            personio_info("⚠️ Unerwartete Antwort (HTTP $httpcode, {$duration} ms): " . personio_shorten($response));
    }

    personio_notify_admin("Personio-Antwort HTTP $httpcode: " . personio_shorten($response), $raw_fields);
    return false;
}

/**
 * Prüft die Pflichtfelder, bevor an Personio gesendet wird.
 *
 * @return string[] Liste der fehlenden/ungültigen Felder (leer = alles ok)
 */
function personio_validate_payload(array $data): array {
    $missing = [];

    if (empty($data['job_position_id']) || !is_int($data['job_position_id'])) {
        $missing[] = 'job_position_id';
    }
    if (trim((string) ($data['last_name'] ?? '')) === '') {
        $missing[] = 'last_name';
    }
    if (!is_email((string) ($data['email'] ?? ''))) {
        $missing[] = 'email';
    }

    return $missing;
}

/**
 * Langen API-Response für Logs kürzen.
 */
function personio_shorten($text, int $max = 500): string {
    $text = (string) $text;
    return mb_strlen($text) > $max ? mb_substr($text, 0, $max) . ' …[gekürzt]' : $text;
}

/**
 * Admin per Mail informieren, wenn eine Bewerbung NICHT übertragen wurde –
 * damit keine Bewerbung verloren geht. Enthält die Formulardaten.
 */
function personio_notify_admin(string $reason, $raw_fields): void {
    $to = apply_filters('personio_error_mail_recipient', get_option('admin_email'));
    if (empty($to)) {
        return;
    }

    $lines = [];
    foreach ((array) $raw_fields as $id => $field) {
        $label   = personio_beautify_label((string) $id, (array) $field);
        $lines[] = $label . ': ' . (is_array($field) && isset($field['value']) ? $field['value'] : '');
    }

    $subject = '[Personio] Bewerbung konnte nicht übertragen werden';
    $body    = "Eine Bewerbung über die Website konnte nicht an Personio übertragen werden.\n\n"
             . "Grund: $reason\n"
             . 'Log-Referenz: ' . personio_request_id() . "\n\n"
             . "Formulardaten:\n" . implode("\n", $lines) . "\n\n"
             . 'Bitte die Bewerbung manuell in Personio anlegen.';

    $sent = wp_mail($to, $subject, $body);
    personio_info($sent ? '📧 Admin-Benachrichtigung versendet.' : '⚠️ Admin-Benachrichtigung konnte nicht versendet werden.');
}

/* -------------------------------------------------------------------------
 * Payload aufbauen
 * ---------------------------------------------------------------------- */

function build_application_data_from_record($record) {
    $form_name  = $record->get_form_settings('form_name');
    $raw_fields = $record->get('fields');

    // Hilfsfunktion: Wert eines Feldes anhand der ID holen
    $get_field_value = function ($id) use ($raw_fields) {
        return isset($raw_fields[$id]['value']) ? trim((string) $raw_fields[$id]['value']) : '';
    };

    // --- Gemeinsame Basisfelder (beide Formulare) ---
    $stelle = $get_field_value('stelle');
    personio_info("Stelle aus Formular: '$stelle'");

    $applicationData = [
        'job_position_id'       => get_jobID($stelle),
        'first_name'            => $get_field_value('surename'),
        'last_name'             => $get_field_value('lastname'),
        'email'                 => $get_field_value('email'),
        'recruiting_channel_id' => PERSONIO_RECRUITING_CHANNEL_ID,
        'message'               => $get_field_value('message'),
        'application_date'      => date('Y-m-d'),
        'phase'                 => PERSONIO_PHASE,
    ];

    // --- Dokumente ---
    $fileString = post_files_and_return_document_id($get_field_value);
    personio_debug_log('DocumentHandler – fileString: ' . json_encode($fileString, JSON_UNESCAPED_UNICODE));

    $filesArray = build_files_array($fileString);
    personio_info('Dokumente für Payload: ' . count($filesArray));

    if (!empty($filesArray)) {
        $applicationData['files'] = $filesArray;
    }

    // --- Basis-Attribute ---
    $attributes = [
        ['id' => 'phone',                    'value' => $get_field_value('telefon')],
        ['id' => 'location',                 'value' => trim($get_field_value('ort') . ' ' . $get_field_value('postleitzahl'))],
        ['id' => 'custom_attribute_4072699', 'value' => trim($get_field_value('strase') . ' ' . $get_field_value('hausnummer'))], // Straße + Hausnummer
    ];

    // --- Zusätzliche Attribute (Fragen) ---
    // Früher wurden diese nur bei Formularen ≠ 'Stellenangebot' übertragen. Das Formular
    // 'Stellenangebot' kann aber ebenfalls die Fragen enthalten (25 statt 11 Felder) – diese
    // gingen dann verloren. Jetzt entscheidet allein, ob das Feld im Formular vorhanden ist.
    personio_info("Formular: '$form_name'");

    $extra = [
        'custom_attribute_4135279' => 'geburtsdatum',
        'custom_attribute_4063194' => 'bildungsabschluss',
        'custom_attribute_4135274' => 'fachrichtung',
        'custom_attribute_4072657' => 'relevante_berufserfahrung',
        'custom_attribute_4135275' => 'Jobtitel',
        'custom_attribute_4135276' => 'anforderungen',
        'custom_attribute_4135277' => 'eintritt',
        'custom_attribute_4135278' => 'gehalt',
        'custom_attribute_4140453' => 'tank_stueckgut',      // Selbsteinschätzung
        'custom_attribute_4140489' => 'berufserfahrungen',
        'custom_attribute_4140491' => 'deutsch',
        'custom_attribute_4140492' => 'englisch',
        'custom_attribute_4140493' => 'weitere_sprachen',
        'custom_attribute_4140495' => 'position',
        'custom_attribute_4140497' => 'aktuellerjob',        // war vorher leer (Tippfehler $akutellerJob)
        'custom_attribute_4140500' => 'schule',
        'custom_attribute_4140501' => 'abschluss',
        'custom_attribute_4140507' => 'beruf',
    ];

    $mapped = 0;
    foreach ($extra as $attrId => $fieldId) {
        if (isset($raw_fields[$fieldId])) {
            $attributes[] = ['id' => $attrId, 'value' => $get_field_value($fieldId)];
            $mapped++;
        }
    }
    personio_info("Zusatzfragen zugeordnet: $mapped von " . count($extra));

    $applicationData['attributes'] = $attributes;

    // --- Auffangnetz: nicht zugeordnete Felder in die Nachricht übernehmen ---
    // Damit keine Angabe des Bewerbers verloren geht, auch wenn ein Feld (neu, umbenannt)
    // keinem Personio-Attribut zugeordnet ist.
    $used_fields = array_merge(
        ['stelle', 'surename', 'lastname', 'email', 'message', 'telefon', 'ort', 'postleitzahl', 'strase', 'hausnummer', 'fileupload'],
        array_values($extra)
    );
    $ignored_types = ['upload', 'hidden', 'html', 'step', 'acceptance', 'recaptcha', 'recaptcha_v3', 'honeypot', 'submit'];

    $extra_lines = [];
    $extra_ids   = [];
    foreach (get_unused_fields_from_record_with_description($record, $used_fields) as $id => $field) {
        $type  = $raw_fields[$id]['type'] ?? '';
        $value = trim((string) $field['value']);
        if ($value === '' || in_array($type, $ignored_types, true)) {
            continue;
        }
        $label         = personio_beautify_label((string) $id, (array) $raw_fields[$id]);
        $extra_lines[] = $label . ': ' . $value;
        $extra_ids[]   = $id;
    }

    if (!empty($extra_lines)) {
        personio_info('ℹ️ Nicht zugeordnete Felder in Nachricht übernommen: ' . implode(', ', $extra_ids));
        $message = trim((string) $applicationData['message']);
        $applicationData['message'] = ($message !== '' ? $message . "\n\n" : '')
            . "Weitere Angaben aus dem Formular:\n" . implode("\n", $extra_lines);
    }

    return $applicationData;
}

/* -------------------------------------------------------------------------
 * Job-ID anhand des Stellentitels ermitteln
 * ---------------------------------------------------------------------- */

/**
 * Normalisiert Jobtitel für den Vergleich:
 * HTML-Entities, Gedankenstriche (– —) → '-', geschützte Leerzeichen, doppelte Leerzeichen, Groß/Klein.
 */
function personio_normalize_title($s): string {
    $s = html_entity_decode((string) $s, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $s = str_replace(["\u{2013}", "\u{2014}", "\u{00A0}"], ['-', '-', ' '], $s);
    $s = preg_replace('/\s+/u', ' ', $s);
    return mb_strtolower(trim($s), 'UTF-8');
}

/**
 * Sucht im gespeicherten Job-Map transient nach einem Jobnamen.
 *
 * @param string $searchName Name des Jobs, nach dem gesucht wird.
 * @return int|false Job-ID bei Treffer, sonst false.
 */
function get_jobID(string $searchName) {
    if (trim($searchName) === '') {
        personio_info('❌ Feld "stelle" ist leer – keine Job-ID ermittelbar.');
        return false;
    }

    $job_map = get_transient('personio_job_map');
    if (empty($job_map) || !is_array($job_map)) {
        personio_info('❌ Kein Job-Cache (Transient personio_job_map) gefunden.');
        return false;
    }

    $needle = personio_normalize_title($searchName);

    foreach ($job_map as $jobId => $jobName) {
        if (personio_normalize_title($jobName) === $needle) {
            personio_info("✔ Job gefunden: [$jobId] $jobName");
            return (int) $jobId;
        }
    }

    // Nicht gefunden: komplette Liste loggen, damit die Abweichung sofort sichtbar ist
    $list = [];
    foreach ($job_map as $jobId => $jobName) {
        $list[] = "[$jobId] $jobName";
    }
    personio_info("❌ Job '$searchName' nicht im Cache gefunden (" . count($job_map) . ' Jobs). Normalisiert gesucht: ' . "'$needle'");
    personio_info('Verfügbare Jobs: ' . implode(' | ', $list));

    return false;
}

/* -------------------------------------------------------------------------
 * Hilfsfunktionen
 * ---------------------------------------------------------------------- */

function personio_beautify_label(string $id, array $field): string {
    // Nutze label/title, wenn vorhanden
    if (!empty($field['label'])) {
        return $field['label'];
    }
    if (!empty($field['title'])) {
        return $field['title'];
    }

    // Field_IDs mit _ oder - trennen und kapitalisieren
    $parts = preg_split('/[_-]/', $id);
    return implode(' ', array_map('ucfirst', $parts));
}

/**
 * Baut das "files"-Array für die Personio-API auf, basierend auf einem kommagetrennten UUID-String.
 *
 * @param string $fileString Kommagetrennter String mit UUIDs.
 * @return array Formatierter Array für das "files"-Feld in der Bewerbung.
 */
function build_files_array($fileString) {
    if (empty($fileString)) {
        return [];
    }

    $files   = [];
    $skipped = 0;
    $uuids   = array_filter(array_map('trim', explode(',', (string) $fileString)));

    foreach ($uuids as $uuid) {
        if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $uuid)) {
            $files[] = [
                'uuid'              => $uuid,
                'original_filename' => 'upload.png',
                'category'          => 'cv',
            ];
        } else {
            $skipped++;
            personio_debug_log('Kein UUID-Format, übersprungen: ' . $uuid);
        }
    }

    // Nur warnen, wenn tatsächlich etwas UUID-ähnliches verworfen wurde – nicht beim "keine Dokumente"-Platzhalter
    if ($skipped > 0 && empty($files) && stripos((string) $fileString, 'keine Dokumente') !== false) {
        personio_info('ℹ️ Keine Dokumente hochgeladen.');
    } elseif ($skipped > 0) {
        personio_info("⚠️ $skipped Eintrag/Einträge ohne gültige UUID übersprungen.");
    }

    return $files;
}

/**
 * Gibt alle Formularfelder aus dem Record zurück, die NICHT in der Liste der verwendeten Feld-IDs enthalten sind.
 *
 * @param object $record      Der Formular-Record (z. B. aus Elementor).
 * @param array  $used_fields Array mit Feld-IDs, die bereits verarbeitet wurden.
 * @return array [ 'feld_id' => [ 'label' => '...', 'value' => '...' ], ... ]
 */
function get_unused_fields_from_record_with_description($record, $used_fields) {
    $raw_fields    = $record->get('fields');
    $unused_fields = [];

    foreach ($raw_fields as $id => $field) {
        if (!in_array($id, $used_fields, true)) {
            $unused_fields[$id] = [
                'label' => $field['label'] ?? '',
                'value' => $field['value'] ?? '',
            ];
        }
    }

    return $unused_fields;
}