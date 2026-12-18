<?php

namespace PcmConnector;

final class Transport
{
    public static function endpoint($url)
    {
        $parts = parse_url($url);
        if (!filter_var($url, FILTER_VALIDATE_URL) || ($parts['scheme'] ?? '') !== 'https'
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])
        ) {
            throw new \InvalidArgumentException('Use an HTTPS panel URL without credentials, query string or fragment.');
        }

        return rtrim($url, '/');
    }

    public static function connectorUrl($endpoint, $id, $action)
    {
        $path = '/api/connector/'.$id.'/'.$action;
        if (substr($endpoint, -10) === '/index.php') {
            return $endpoint.'?route='.rawurlencode($path);
        }

        return $endpoint.$path;
    }

    public function post($url, $token, array $payload, $expected)
    {
        $body = json_encode($payload);
        if ($body === false) {
            throw new \RuntimeException('The report could not be encoded.');
        }

        for ($attempt = 1; $attempt <= 2; ++$attempt) {
            $response = '';
            $curl = curl_init($url);
            curl_setopt_array($curl, [
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => $body,
                CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Authorization: Bearer '.$token],
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
                CURLOPT_CONNECTTIMEOUT => 3,
                CURLOPT_TIMEOUT => 8,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_WRITEFUNCTION => static function ($handle, $chunk) use (&$response) {
                    $response .= $chunk;

                    return strlen($response) <= 8192 ? strlen($chunk) : 0;
                },
            ]);
            $ok = curl_exec($curl) !== false;
            $status = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
            curl_close($curl);
            if ($ok && $status === 200) {
                $data = json_decode($response, true);
                if (!is_array($data) || ($data[$expected] ?? null) !== true) {
                    throw new \RuntimeException('Invalid response from the central panel.');
                }

                return $data;
            }
            if ($attempt === 2 || ($ok && !in_array($status, [502, 503, 504], true))) {
                throw new \RuntimeException($status ? 'The central panel returned HTTP '.$status.'.' : 'The central panel could not be reached.');
            }
            usleep(250000);
        }
    }
}
