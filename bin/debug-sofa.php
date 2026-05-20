<?php
require dirname(__DIR__) . '/vendor/autoload.php';

use Symfony\Component\HttpClient\HttpClient;

$headers = [
    'User-Agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/134.0.0.0 Safari/537.36',
    'Accept' => 'text/html,application/xhtml+xml,application/xml;q=0.9,image/avif,image/webp,image/apng,*/*;q=0.8,application/signed-exchange;v=b3;q=0.7',
    'Accept-Language' => 'en-US,en;q=0.9',
    'Cache-Control' => 'max-age=0',
    'Priority' => 'u=0, i',
    'Sec-Ch-Ua' => '"Chromium";v="134", "Not:A-Brand";v="24", "Google Chrome";v="134"',
    'Sec-Ch-Ua-Mobile' => '?0',
    'Sec-Ch-Ua-Platform' => '"Windows"',
    'Sec-Fetch-Dest' => 'document',
    'Sec-Fetch-Mode' => 'navigate',
    'Sec-Fetch-Site' => 'none',
    'Sec-Fetch-User' => '?1',
    'Upgrade-Insecure-Requests' => '1',
];

$http = HttpClient::create(['headers' => $headers, 'timeout' => 20]);
$url = 'https://api.sofascore.com/api/v1/sport/football/scheduled-events/2026-05-19';
$resp = $http->request('GET', $url);
echo "Status: " . $resp->getStatusCode() . "\n";
echo "Body length: " . strlen($resp->getContent(false)) . "\n";
echo "Body head: " . substr($resp->getContent(false), 0, 200) . "\n";
