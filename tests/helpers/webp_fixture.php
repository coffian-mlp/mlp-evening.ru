<?php

function webp_chunk(string $type, string $payload): string {
    return $type . pack('V', strlen($payload)) . $payload . (strlen($payload) % 2 ? "\0" : '');
}

function webp_u24(int $value): string {
    return substr(pack('V', $value), 0, 3);
}

function webp_still(int $width = 48, int $height = 48, int $rgba = 0xff0000, int $quality = 100): string {
    $image = imagecreatetruecolor($width, $height);
    imagealphablending($image, false);
    imagesavealpha($image, true);
    imagefill($image, 0, 0, $rgba);
    ob_start();
    try {
        imagewebp($image, null, $quality);
        return ob_get_contents();
    } finally {
        ob_end_clean();
    }
}

// Собирает контейнер с кадровыми битстримами, закодированными штатным GD.
function webp_fixture(?array $frames = null, int $width = 48, int $height = 48, int $background = 0x00000000): string {
    $frames ??= [
        ['image' => webp_still()],
        ['image' => webp_still(rgba: 0x00ff00)],
    ];
    $body = webp_chunk('VP8X', "\x12\0\0\0" . webp_u24($width - 1) . webp_u24($height - 1))
        . webp_chunk('ANIM', pack('Vv', $background, 0));
    foreach ($frames as $frame) {
        $image = $frame['image'];
        [$w, $h] = getimagesizefromstring($image);
        $header = webp_u24(intdiv($frame['x'] ?? 0, 2)) . webp_u24(intdiv($frame['y'] ?? 0, 2))
            . webp_u24(($frame['w'] ?? $w) - 1) . webp_u24(($frame['h'] ?? $h) - 1)
            . webp_u24($frame['delay'] ?? 100) . chr($frame['flags'] ?? 0);
        // Для ALPH + VP8 расширенный заголовок статической картинки отсутствует внутри ANMF.
        $chunks = substr($image, substr($image, 12, 4) === 'VP8X' ? 30 : 12);
        $body .= webp_chunk('ANMF', $header . $chunks);
    }
    return 'RIFF' . pack('V', 4 + strlen($body)) . 'WEBP' . $body;
}
