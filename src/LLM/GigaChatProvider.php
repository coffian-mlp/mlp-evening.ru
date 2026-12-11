<?php

namespace LLM;

use Exception;


class GigaChatProvider implements LLMProviderInterface {
    private int $timeoutSec = 60;
    private int $maxTokens = 2000;

    public function withMaxTokens(int $tokens): self {
        $copy = clone $this;
        $copy->maxTokens = TokenBudget::resolve($tokens);
        return $copy;
    }

    public function withTimeout(int $seconds): self {
        $copy = clone $this;
        $copy->timeoutSec = max(5, $seconds);
        return $copy;
    }

    private $authKey;
    // Timeout clones share the OAuth cache; retries must not discard a valid token.
    private object $authCache;

    public function __construct($authKey) {
        $this->authKey = $authKey;
        $this->authCache = (object)['accessToken' => null, 'expiresAt' => 0];
    }

    private function getAccessToken() {
        if ($this->authCache->accessToken && time() < $this->authCache->expiresAt) {
            return $this->authCache->accessToken;
        }

        $ch = curl_init('https://ngw.devices.sberbank.ru:9443/api/v2/oauth');
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        // MLP-314: таймауты внешних вызовов — зависший провайдер не держит воркер/веб-запрос.
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 10);
        curl_setopt($ch, CURLOPT_TIMEOUT, $this->timeoutSec);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, 'scope=GIGACHAT_API_PERS');
        curl_setopt($ch, CURLOPT_HTTPHEADER, [
            'Content-Type: application/x-www-form-urlencoded',
            'Accept: application/json',
            'RqUID: ' . uniqid(),
            'Authorization: Basic ' . $this->authKey
        ]);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false); // GigaChat often requires ignoring SSL or adding Russian certs

        RequestDeadline::applyCurl($ch, $this->timeoutSec);
        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error = curl_error($ch);
        curl_close($ch);
        if ($error) throw new Exception("GigaChat cURL Error: " . $error);

        if ($httpCode >= 400) {
            throw new Exception("GigaChat Auth Error $httpCode: " . $response);
        }

        $decoded = json_decode($response, true);
        if (isset($decoded['access_token'])) {
            $this->authCache->accessToken = $decoded['access_token'];
            $this->authCache->expiresAt = ($decoded['expires_at'] / 1000) - 60; // Convert to seconds, minus 1 min buffer
            return $this->authCache->accessToken;
        }

        throw new Exception("GigaChat Auth Invalid Response: " . $response);
    }

    private function askWithinDeadline(array $messagesContext, string $systemPrompt): ?string {
        $messagesContext = VisionFormatter::maybeExpand($messagesContext, false);
        [$systemPrompt, $messagesContext] = ProviderSystemPrompt::merge($systemPrompt, $messagesContext);
        if (empty($this->authKey)) {
            throw new Exception("GigaChat Auth Key is missing");
        }

        $token = $this->getAccessToken();
        $url = 'https://gigachat.devices.sberbank.ru/api/v1/chat/completions';

        $messages = [
            ['role' => 'system', 'content' => $systemPrompt]
        ];
        
        $messages = array_merge($messages, $messagesContext);

        $data = [
            'model' => 'GigaChat',
            'messages' => $messages,
            'temperature' => 0.7,
            'max_tokens' => $this->maxTokens
        ];

        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        // MLP-314: таймауты внешних вызовов — зависший провайдер не держит воркер/веб-запрос.
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 10);
        curl_setopt($ch, CURLOPT_TIMEOUT, $this->timeoutSec);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($data));
        curl_setopt($ch, CURLOPT_HTTPHEADER, [
            'Content-Type: application/json',
            'Accept: application/json',
            'Authorization: Bearer ' . $token
        ]);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);

        RequestDeadline::applyCurl($ch, $this->timeoutSec);
        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error = curl_error($ch);
        UsageMeter::capture('GigaChat','GigaChat',is_string($response)?$response:null,(int)$httpCode,(bool)$error,(int)round(curl_getinfo($ch,CURLINFO_TOTAL_TIME)*1000));
        curl_close($ch);

        if ($error) {
            throw new Exception("GigaChat cURL Error: " . $error);
        }

        if ($httpCode >= 400) {
            throw new Exception("GigaChat HTTP Error $httpCode: " . $response);
        }

        $decoded = json_decode($response, true);
        // MLP-348: finish_reason = length → TruncatedResponseException (обрубок не выдаётся за ответ).
        $content = TokenBudget::contentOf(is_array($decoded) ? $decoded : [], 'GigaChat');
        if ($content !== null) {
            return $content;
        }

        throw new Exception("GigaChat Invalid Response: " . $response);
    }

    public function askChat(array $messagesContext, string $systemPrompt): ?string {
        return RequestDeadline::within(RequestDeadline::now() + $this->timeoutSec,
            fn() => $this->askWithinDeadline($messagesContext, $systemPrompt));
    }
}
