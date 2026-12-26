<?php

namespace ESolution\WhatsApp\Services\TechProvider;

use ESolution\WhatsApp\Models\WhatsappAccount;
use Illuminate\Support\Facades\Http;

class MediaService
{
    public function __construct(protected array $config) {}

    protected function baseUrl(string $path = ''): string
    {
        $base = rtrim($this->config['base_url'] ?? 'https://graph.facebook.com/v23.0', '/');
        return $path ? "{$base}/" . ltrim($path, '/') : $base;
    }

    protected function client(WhatsappAccount $acc)
    {
        return Http::withToken($acc->access_token)
            ->acceptJson()
            ->asJson()
            ->timeout(60); // Media can be large
    }

    /**
     * Upload media to Meta.
     */
    public function upload(WhatsappAccount $acc, string $filePath, string $type): array
    {
        $url = $this->baseUrl("{$acc->phone_number_id}/media");

        $res = Http::withToken($acc->access_token)
            ->attach('file', file_get_contents($filePath), basename($filePath))
            ->post($url, [
                'messaging_product' => 'whatsapp',
                'type' => $type,
            ]);

        if (!$res->successful()) {
            throw new \RuntimeException('Failed to upload media: ' . $res->body());
        }

        return $res->json();
    }

    /**
     * Get media URL / metadata.
     */
    public function getMedia(WhatsappAccount $acc, string $mediaId): array
    {
        // phone_number_id: Graph only serves media uploaded on this account's number.
        $url = $this->baseUrl($mediaId);
        $res = $this->client($acc)->get($url, ['phone_number_id' => $acc->phone_number_id]);

        if (!$res->successful()) {
            throw new \RuntimeException('Failed to get media: ' . $res->body());
        }

        return $res->json();
    }

    /**
     * Delete media.
     */
    public function deleteMedia(WhatsappAccount $acc, string $mediaId): bool
    {
        $url = $this->baseUrl($mediaId) . '?' . http_build_query(['phone_number_id' => $acc->phone_number_id]);
        $res = $this->client($acc)->delete($url);

        return $res->successful();
    }
}
