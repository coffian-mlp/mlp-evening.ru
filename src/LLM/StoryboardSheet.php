<?php

namespace LLM;

/** Общие лимиты, выбор кадров по времени и нумерованная сетка для vision. */
final class StoryboardSheet {
    public const MAX_BYTES = 33554432;
    public const MAX_FRAMES = 1000;
    public const MAX_DECODED_PIXELS = 300000000;
    public const TIME_NS = 2000000000;

    private array $samples;
    private int $cell = 0;
    private int $grid;
    private int $dw;
    private int $dh;
    private int $cw;
    private int $ch;
    private \GdImage $sheet;

    public function __construct(private int $width, private int $height, array $frames, int $workingBytes, private int $deadline) {
        $this->samples = self::samples($frames);
        $this->grid = count($this->samples) <= 4 ? 2 : 3;
        $scale = min(512 / max($width, $height), max(1, 32 / min($width, $height)));
        $this->dw = max(1, (int)round($width * $scale));
        $this->dh = max(1, (int)round($height * $scale));
        $this->cw = max(32, $this->dw);
        $this->ch = max(32, $this->dh);
        $sheetWidth = $this->cw * $this->grid;
        $sheetHeight = $this->ch * $this->grid;
        if ($workingBytes + $sheetWidth * $sheetHeight * 4 + 16777216 > self::availableMemory()) {
            throw new \RuntimeException('Storyboard memory budget');
        }
        self::budget($deadline);
        $this->sheet = imagecreatetruecolor($sheetWidth, $sheetHeight);
        imagefill($this->sheet, 0, 0, 0xffffff);
    }

    public function sample(\GdImage $canvas, int $frameIndex): void {
        while (($this->samples[$this->cell] ?? null) === $frameIndex) {
            self::budget($this->deadline);
            $x = ($this->cell % $this->grid) * $this->cw;
            $y = intdiv($this->cell, $this->grid) * $this->ch;
            imagecopyresampled($this->sheet, $canvas, $x + intdiv($this->cw - $this->dw, 2),
                $y + intdiv($this->ch - $this->dh, 2), 0, 0, $this->dw, $this->dh, $this->width, $this->height);
            imagefilledrectangle($this->sheet, $x, $y, $x + 13, $y + 12, 0xffffff);
            imagestring($this->sheet, 1, $x + 2, $y + 2, (string)($this->cell + 1), 0x222222);
            $this->cell++;
        }
    }

    /** @return ?array{jpeg: string, frames: int} */
    public function finish(): ?array {
        for ($i = 1; $i < $this->grid; $i++) {
            imageline($this->sheet, $i * $this->cw, 0, $i * $this->cw, imagesy($this->sheet) - 1, 0xaaaaaa);
            imageline($this->sheet, 0, $i * $this->ch, imagesx($this->sheet) - 1, $i * $this->ch, 0xaaaaaa);
        }
        self::budget($this->deadline);
        ob_start();
        try { imagejpeg($this->sheet, null, VisionFormatter::JPEG_QUALITY); $jpeg = ob_get_contents(); }
        finally { ob_end_clean(); }
        self::budget($this->deadline);
        return $jpeg !== false && $jpeg !== '' ? ['jpeg' => $jpeg, 'frames' => $this->cell] : null;
    }

    public static function budget(int $deadline): void {
        if (hrtime(true) >= $deadline) throw new \RuntimeException('Storyboard time budget');
    }

    private static function samples(array $frames): array {
        if (count($frames) <= 9) return array_keys($frames);
        $total = array_sum(array_column($frames, 'delay'));
        $samples = []; $index = 0; $end = $frames[0]['delay'];
        for ($i = 0; $i < 9; $i++) {
            $time = ($total - 1) * $i / 8;
            while ($time >= $end && $index < count($frames) - 1) $end += $frames[++$index]['delay'];
            $samples[] = $index;
        }
        return $samples;
    }

    /** Учитывает одновременно входную строку и её копию при чтении или дописывании. */
    public static function inputBudget(int $limit): int {
        return min($limit, intdiv(max(0, self::availableMemory() - 16777216), 2));
    }

    private static function availableMemory(): int {
        $limit = ini_parse_quantity(ini_get('memory_limit'));
        return $limit > 0 ? max(0, min(268435456, $limit - memory_get_usage(true))) : 268435456;
    }
}
