<?php
function personio_api_fetch_and_store_jobs() {
    personio_log('[PersonioAPI] personio_api_fetch_and_store_jobs() gestartet.');
    $token = get_personio_access_token();
    if (!$token) return false;

    $url = 'https://api.personio.de/v2/recruiting/jobs?limit=100';

    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_HTTPHEADER, [
        'Accept: application/json',
        'Beta: true',
        'Authorization: Bearer ' . $token,
        'X-PERSONIO-APP-ID: MEINE_APP',
        'X-PERSONIO-PARTNER-ID: MEINE_FIRMA'
    ]);

    $response = curl_exec($ch);
    if (curl_errno($ch)) {
        personio_log("[PersonioAPI][Fehler] cURL Fehler: " . curl_error($ch));
        curl_close($ch);
        return false;
    }

    $http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($http_code !== 200) {
        personio_log("[PersonioAPI][Fehler] HTTP-Code $http_code: $response");
        return false;
    }

    $data = json_decode($response, true);
    $jobs = $data['_data'] ?? [];

    $job_map = [];
    foreach ($jobs as $job) {
        if (isset($job['id'], $job['name'])) {
            $job_map[$job['id']] = $job['name'];
        }
    }

    set_transient('personio_job_map', $job_map, 3600);
    personio_log("[PersonioAPI] " . count($job_map) . " Jobs gespeichert.");
    return $job_map;
}
