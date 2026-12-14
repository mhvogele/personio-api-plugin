<?php
function get_personio_access_token() {
    personio_log('[PersonioAPI] get_personio_access_token() gestartet.');
    $cached_token = get_transient('personio_access_token');

    if ($cached_token !== false) {
        personio_log('[PersonioAPI] Token aus Cache geladen.');
        return $cached_token;
    }

    $client_id = 'papi-334f4566-7f05-4d52-85bc-3ebd7a38209e';
    $client_secret = 'papi-MWZmYjY0ODEtNGVhNi00MzE1LWJjZGItNjgxYmU4MTBkMzFh';

    $url = 'https://api.personio.de/v2/auth/token';

    $postFields = http_build_query([
        'grant_type' => 'client_credentials',
        'client_id' => $client_id,
        'client_secret' => $client_secret
    ]);

    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS, $postFields);
    curl_setopt($ch, CURLOPT_HTTPHEADER, [
        'Accept: application/json',
        'Content-Type: application/x-www-form-urlencoded',
        'X-PERSONIO-PARTNER-ID: MEINE_FIRMA',
        'X-PERSONIO-APP-ID: MEINE_APP',
    ]);

    $response = curl_exec($ch);
    if (curl_errno($ch)) {
        personio_log("[PersonioAPI][Fehler] cURL-Fehler: " . curl_error($ch));
        curl_close($ch);
        return false;
    }

    $httpcode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($httpcode !== 200) {
        personio_log("[PersonioAPI][Fehler] HTTP-Code $httpcode: $response");
        return false;
    }

    $data = json_decode($response, true);
    if (!isset($data['access_token'])) {
        personio_log("[PersonioAPI][Fehler] Kein Token erhalten: " . print_r($data, true));
        return false;
    }

    $token = $data['access_token'];
    set_transient('personio_access_token', $token, 60 * 60 * 23);
    personio_log('[PersonioAPI] Neuer Token gespeichert.');
    return $token;
}
