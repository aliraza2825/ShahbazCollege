<?php
defined('BASEPATH') OR exit('No direct script access allowed');

/** FCM HTTP v1 sender. Keep the service-account JSON outside the web root. */
class Fcm_sender {
    private function request($url, $headers, $body) {
        $ch = curl_init($url);
        curl_setopt_array($ch, array(
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_SSL_VERIFYPEER => true,
        ));
        $response = curl_exec($ch);
        $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error = curl_error($ch);
        curl_close($ch);
        if ($response === false || $status < 200 || $status >= 300) {
            $decoded = json_decode((string) $response, true);
            $reason = isset($decoded['error']['status']) ? $decoded['error']['status'] : ($error ?: 'remote service rejected request');
            log_message('error', 'FCM request failed (HTTP ' . $status . '): ' . $reason);
            return null;
        }
        return json_decode($response, true);
    }

    private function accessToken($credentials) {
        static $cached = null;
        static $expires = 0;
        if ($cached && time() < $expires - 60) return $cached;
        if (empty($credentials['client_email']) || empty($credentials['private_key'])) return null;
        $encode = function ($value) { return rtrim(strtr(base64_encode($value), '+/', '-_'), '='); };
        $now = time();
        $tokenUrl = 'https://oauth2.googleapis.com/token';
        $header = $encode(json_encode(array('alg' => 'RS256', 'typ' => 'JWT')));
        $claims = $encode(json_encode(array(
            'iss' => $credentials['client_email'],
            'scope' => 'https://www.googleapis.com/auth/firebase.messaging',
            'aud' => $tokenUrl,
            'iat' => $now,
            'exp' => $now + 3600,
        )));
        $signature = '';
        if (!openssl_sign($header . '.' . $claims, $signature, $credentials['private_key'], OPENSSL_ALGO_SHA256)) {
            log_message('error', 'FCM service-account signing failed');
            return null;
        }
        $result = $this->request($tokenUrl, array('Content-Type: application/x-www-form-urlencoded'), http_build_query(array(
            'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
            'assertion' => $header . '.' . $claims . '.' . $encode($signature),
        )));
        if (empty($result['access_token'])) return null;
        $cached = $result['access_token'];
        $expires = $now + (isset($result['expires_in']) ? (int) $result['expires_in'] : 3600);
        return $cached;
    }

    // Send only after a successful save, when the application ID is available.
    public function admissionSubmitted($db, $applicationId, $first, $last) {
        $users = $db->select('user_id, device_id')->where_in('designation_id', array(7, 4))
            ->where('status', 1)->get('users')->result_array();
        $seen = array();
        foreach ($users as $user) {
            $token = trim((string) $user['device_id']);
            if ($token === '' || isset($seen[$token])) continue;
            $seen[$token] = true;
            $this->send($token, "$first $last Submitted Application",
                "An admission application from $first $last. Please Review it.",
                array('screen' => 'applications', 'record_id' => (int) $applicationId,
                      'recipient_id' => (int) $user['user_id']));
        }
    }

    public function send($token, $title, $body, $data = array()) {
        if (!is_string($token) || trim($token) === '' || $token === 'flutter') return false;
        $path = getenv('GOOGLE_APPLICATION_CREDENTIALS');
        if (!$path || !is_readable($path)) {
            log_message('error', 'FCM credentials are not configured or readable');
            return false;
        }
        $credentials = json_decode(file_get_contents($path), true);
        if (!is_array($credentials) || empty($credentials['project_id'])) {
            log_message('error', 'FCM credentials are invalid');
            return false;
        }
        $accessToken = $this->accessToken($credentials);
        if (!$accessToken) return false;
        $values = array('title' => (string) $title, 'message' => (string) $body);
        foreach ($data as $key => $value) $values[(string) $key] = (string) $value;
        $message = array(
            'token' => $token,
            'notification' => array('title' => (string) $title, 'body' => (string) $body),
            'data' => $values,
            'android' => array('priority' => 'high', 'notification' => array('channel_id' => 'high_importance_channel')),
        );
        $url = 'https://fcm.googleapis.com/v1/projects/' . rawurlencode($credentials['project_id']) . '/messages:send';
        $result = $this->request($url, array('Content-Type: application/json', 'Authorization: Bearer ' . $accessToken), json_encode(array('message' => $message)));
        return !empty($result['name']);
    }
}
