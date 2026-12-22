<?php
use Infra\AnnouncementImage;

require_once __DIR__.'/integration_helpers.php';
if (!extension_loaded('gd')) it_skip('GD required');

$source = tempnam(sys_get_temp_dir(), 'ann535');
$root = dirname(__DIR__);
$files = [];
$reject = static function (callable $operation, string $label): void {
    try {
        $operation();
        check(false, $label);
    } catch (InvalidArgumentException $error) {
        check(true, $label);
    }
};
try {
    $sample = imagecreatetruecolor(60, 3);
    imagefill($sample, 0, 0, imagecolorallocate($sample, 45, 114, 78));
    foreach (['imagejpeg', 'imagepng', 'imagewebp'] as $encode) {
        $encode($sample, $source);
        if ($encode === 'imagejpeg') {
            // APP1 with an EXIF marker. Source metadata and trailing bytes must not survive.
            $bytes = file_get_contents($source);
            $exif = "Exif\0\0ann_fixture_metadata";
            file_put_contents($source, substr($bytes, 0, 2)."\xff\xe1".pack('n', strlen($exif)+2).$exif.substr($bytes, 2));
        }
        file_put_contents($source, 'ann_fixture_trailer', FILE_APPEND);
        $candidate = AnnouncementImage::fromFile($source, false);
        check(!file_exists($root.$candidate), "$encode dry run makes no file");
        $files[] = $path = AnnouncementImage::fromFile($source, true);
        check(preg_match('~^/upload/lyra/manual_[a-f0-9]{32}\.jpg$~D', $path) && $path !== $candidate, "$encode uses a random Telegram-compatible path");
        $out = file_get_contents($root.$path);
        check(array_slice(getimagesizefromstring($out), 0, 3) === [60, 3, IMAGETYPE_JPEG], "$encode re-encoded at the aspect ratio boundary");
        check(!str_contains($out, 'ann_fixture_'), "$encode strips metadata and trailing bytes");
    }
    // Four different grey levels make mirrored and rotated corners distinguishable after JPEG encoding.
    $photo = imagecreatetruecolor(64, 32);
    foreach ([16, 80, 144, 208] as $index=>$grey) {
        $x = ($index % 2) * 32;
        $y = intdiv($index, 2) * 16;
        imagefilledrectangle($photo, $x, $y, $x+31, $y+15, imagecolorallocate($photo, $grey, $grey, $grey));
    }
    imagejpeg($photo, $source, 95);
    $jpeg = file_get_contents($source);
    foreach ([1=>'1234', 2=>'2143', 3=>'4321', 4=>'3412', 5=>'1324', 6=>'3142', 7=>'4231', 8=>'2413', 99=>'1234'] as $orientation=>$expected) {
        $little = $orientation % 2 === 0;
        $exif = "Exif\0\0".($little ? 'II' : 'MM').pack($little ? 'vVvvvVvvV' : 'nNnnnNnnN', 42, 8, 1, 0x0112, 3, 1, $orientation, 0, 0);
        file_put_contents($source, substr($jpeg, 0, 2)."\xff\xe1".pack('n', strlen($exif)+2).$exif.substr($jpeg, 2));
        $files[] = $path = AnnouncementImage::fromFile($source, true);
        $out = file_get_contents($root.$path);
        $decoded = imagecreatefromstring($out);
        $w = imagesx($decoded);
        $h = imagesy($decoded);
        $corners = '';
        foreach ([[6,6], [$w-7,6], [6,$h-7], [$w-7,$h-7]] as [$x,$y]) {
            $corners .= 1 + intdiv(imagecolorat($decoded, $x, $y) & 255, 64);
        }
        $dims = $orientation>=5 && $orientation<=8 ? [32,64] : [64,32];
        check([$w,$h]===$dims && $corners===$expected && !str_contains($out, "Exif\0\0"), "EXIF orientation $orientation baked into pixels before metadata removal");
    }
    $reject(fn()=>AnnouncementImage::upload(['tmp_name'=>$source,'error'=>UPLOAD_ERR_OK,'size'=>filesize($source)]), 'HTTP cannot substitute a local file');
    $reject(fn()=>AnnouncementImage::upload(['tmp_name'=>[$source],'error'=>[UPLOAD_ERR_OK]]), 'nested uploads rejected');
    $reject(fn()=>AnnouncementImage::upload(['error'=>UPLOAD_ERR_INI_SIZE]), 'PHP upload limit enforced');
    $reject(fn()=>AnnouncementImage::fromFile('data://text/plain,not-an-image', false), 'no stream wrappers');
    imagepng($sample, $source);
    foreach (['fake JPEG'=>'not a JPEG', 'GIF'=>"GIF89a\x10\x00\x10\x00", 'corrupt PNG'=>substr(file_get_contents($source), 0, 33)] as $label=>$bytes) {
        file_put_contents($source, $bytes);
        $reject(fn()=>AnnouncementImage::fromFile($source, false), "$label rejected");
    }
    imagepng(imagecreatetruecolor(61, 3), $source);
    $reject(fn()=>AnnouncementImage::fromFile($source, false), 'aspect ratio >20 rejected');
    imagepng(imagecreatetruecolor(9501, 500), $source);
    $reject(fn()=>AnnouncementImage::fromFile($source, false), 'sum of dimensions >10000 rejected');
    imagejpeg($sample, $source);
    $handle = fopen($source, 'r+b');
    ftruncate($handle, 10 * 1024 * 1024 + 1);
    fclose($handle);
    $reject(fn()=>AnnouncementImage::fromFile($source, false), 'actual file size >10 MiB rejected');
} finally {
    foreach ($files as $path) {
        AnnouncementImage::discard($path);
        check(!file_exists($root.$path), 'uncommitted image removed');
    }
    unlink($source);
}
it_done();
