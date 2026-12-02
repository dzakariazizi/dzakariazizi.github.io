<?php
declare(strict_types=1);

/** Fungsi bersama untuk semua versi halaman (/ dan /v2/). */
const ROOT = __DIR__ . '/..';

/** File hasil edit dari dashboard admin (menimpa nilai di data/content.php). */
const CONTENT_OVERRIDE = ROOT . '/storage/content.json';

/**
 * Konten website: nilai bawaan dari data/content.php,
 * ditimpa oleh perubahan yang disimpan lewat dashboard admin.
 */
function site_content(bool $fresh = false): array
{
    static $c = null;
    if ($c !== null && !$fresh) {
        return $c;
    }
    $c = require ROOT . '/data/content.php';
    $o = is_file(CONTENT_OVERRIDE) ? json_decode((string)file_get_contents(CONTENT_OVERRIDE), true) : null;
    if (is_array($o)) {
        foreach ($o as $k => $v) {
            if (!array_key_exists($k, $c)) {
                continue;
            }
            $assoc = is_array($c[$k]) && !array_is_list($c[$k]) && is_array($v) && ($v === [] || !array_is_list($v));
            $c[$k] = $assoc ? array_replace($c[$k], $v) : $v;
        }
    }
    return $c;
}

/** Escape untuk output HTML. */
function e(string $s): string
{
    return htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
}

/** Pecah teks jadi kata yang dibungkus span (untuk animasi reveal). */
function words(string $s, string $class = 'w'): string
{
    $out = [];
    foreach (preg_split('/\s+/', trim($s)) as $i => $w) {
        $out[] = '<span class="' . $class . '" style="--wi:' . $i . '"><span>' . e($w) . '</span></span>';
    }
    return implode(' ', $out);
}

/** Daftar gambar di sebuah folder (relatif ke root situs), urut nama file. */
function images_in(string $dir): array
{
    $abs = ROOT . '/' . trim($dir, '/');
    if (!is_dir($abs)) {
        return [];
    }
    $files = glob($abs . '/*.{jpg,jpeg,png,webp,avif,gif,svg,JPG,JPEG,PNG,WEBP}', GLOB_BRACE) ?: [];
    natcasesort($files);
    return array_values(array_map(fn($f) => trim($dir, '/') . '/' . rawurlencode(basename($f)), $files));
}

/** "01-logo-kopi-senja.png" → "Logo Kopi Senja" */
function label_from_file(string $path): string
{
    $name = pathinfo(rawurldecode(basename($path)), PATHINFO_FILENAME);
    $name = preg_replace('/^\d+[\s._-]*/', '', $name);
    return ucwords(trim(str_replace(['-', '_'], ' ', $name)));
}

/** Gambar proyek dari assets/img/work/<slug>/ */
function project_images(array $pr): array
{
    return empty($pr['slug']) ? [] : images_in('assets/img/work/' . basename($pr['slug']));
}

/** Foto profil: assets/img/profile.(jpg|png|webp) */
function profile_photo(): ?string
{
    foreach (['jpg', 'jpeg', 'png', 'webp'] as $ext) {
        if (is_file(ROOT . '/assets/img/profile.' . $ext)) {
            return 'assets/img/profile.' . $ext . '?v=' . filemtime(ROOT . '/assets/img/profile.' . $ext);
        }
    }
    return null;
}

/** Foto potongan (PNG transparan) untuk hero v2: assets/img/profile-cutout.png */
function profile_cutout(): ?string
{
    $f = ROOT . '/assets/img/profile-cutout.png';
    return is_file($f) ? 'assets/img/profile-cutout.png?v=' . filemtime($f) : null;
}

/**
 * Versi berwarna dari foto hitam-putih (untuk efek hover).
 * Hanya dipakai kalau tidak lebih tua dari foto utamanya, supaya foto baru
 * dari dashboard tidak tertimpa warna foto lama.
 */
function profile_color(string $kind): ?string
{
    [$main, $color] = $kind === 'cutout'
        ? ['profile-cutout.png', 'profile-cutout-color.webp']
        : ['profile.jpg', 'profile-color.jpg'];
    $m = ROOT . '/assets/img/' . $main;
    $c = ROOT . '/assets/img/' . $color;
    if (!is_file($m) || !is_file($c) || filemtime($c) < filemtime($m) - 5) {
        return null;
    }
    return 'assets/img/' . $color . '?v=' . filemtime($c);
}

const RASTER_MAX_SIDE   = 2400;
const RASTER_THUMB_SIDE = 800;

/**
 * Muat gambar raster via GD dengan orientasi EXIF & truecolor alpha yang benar.
 * @return array{0:\GdImage,1:int,2:int}|null
 */
function gd_load(string $abs, string $ext): ?array
{
    if (!function_exists('imagecreatetruecolor')) {
        return null;
    }
    $src = match ($ext) {
        'jpg', 'jpeg' => @imagecreatefromjpeg($abs),
        'png'         => @imagecreatefrompng($abs),
        'webp'        => function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($abs) : null,
        default       => null,
    };
    if (!$src) {
        return null;
    }
    if (in_array($ext, ['jpg', 'jpeg'], true) && function_exists('exif_read_data')) {
        $exif = @exif_read_data($abs);
        $ori  = (int)($exif['Orientation'] ?? 1);
        $rot  = match ($ori) { 3 => 180, 6 => -90, 8 => 90, default => 0 };
        if ($rot !== 0) {
            $r = @imagerotate($src, $rot, 0);
            if ($r) {
                $src = $r;
            }
        }
    }
    if (!imageistruecolor($src)) {
        imagepalettetotruecolor($src);
    }
    return [$src, imagesx($src), imagesy($src)];
}

/** Simpan GdImage ke file tujuan dengan dukungan transparansi. */
function gd_save(\GdImage $src, string $dest, string $ext, int $maxSide, int $quality): bool
{
    $w = imagesx($src);
    $h = imagesy($src);
    if ($w <= 0 || $h <= 0) {
        return false;
    }
    $out = $src;
    if (max($w, $h) > $maxSide) {
        $r   = $maxSide / max($w, $h);
        $nw  = max(1, (int)round($w * $r));
        $nh  = max(1, (int)round($h * $r));
        $dst = imagecreatetruecolor($nw, $nh);
        if ($ext !== 'jpg' && $ext !== 'jpeg') {
            imagealphablending($dst, false);
            imagesavealpha($dst, true);
            imagefill($dst, 0, 0, imagecolorallocatealpha($dst, 0, 0, 0, 127));
        }
        imagecopyresampled($dst, $src, 0, 0, 0, 0, $nw, $nh, $w, $h);
        $out = $dst;
    } elseif ($ext !== 'jpg' && $ext !== 'jpeg') {
        imagealphablending($out, false);
        imagesavealpha($out, true);
    }
    return match ($ext) {
        'jpg', 'jpeg' => imagejpeg($out, $dest, $quality),
        'png'         => imagepng($out, $dest, 7),
        'webp'        => function_exists('imagewebp') && imagewebp($out, $dest, $quality),
        default       => false,
    };
}

/**
 * Optimasi gambar raster: resize jika > $maxSide dan (jika $toWebp) konversi ke WebP.
 * Mengembalikan ekstensi akhir file yang tersimpan.
 */
function optimize_raster(string $abs, string $ext, bool $toWebp = true, int $maxSide = RASTER_MAX_SIDE, int $quality = 85): string
{
    $ext = strtolower($ext);
    if (!in_array($ext, ['jpg', 'jpeg', 'png', 'webp'], true) || !is_file($abs)) {
        return $ext;
    }
    $loaded = gd_load($abs, $ext);
    if (!$loaded) {
        return $ext;
    }
    [$src, $w, $h] = $loaded;
    $wantExt = ($toWebp && function_exists('imagewebp')) ? 'webp' : $ext;
    if (max($w, $h) <= $maxSide && $wantExt === $ext && $ext === 'webp') {
        return $ext;
    }
    $base    = preg_replace('/\.[^.]+$/', '', $abs);
    $tmpDest = $base . '.opt-' . bin2hex(random_bytes(3)) . '.' . $wantExt;
    if (!gd_save($src, $tmpDest, $wantExt, $maxSide, $quality) || !is_file($tmpDest) || filesize($tmpDest) === 0) {
        @unlink($tmpDest);
        return $ext;
    }
    @chmod($tmpDest, 0644);
    $origSize = (int)@filesize($abs);
    $newSize  = (int)@filesize($tmpDest);
    if (max($w, $h) <= $maxSide && $origSize > 0 && $newSize >= $origSize) {
        @unlink($tmpDest);
        return $ext;
    }
    $finalDest = $base . '.' . $wantExt;
    if ($finalDest !== $abs) {
        @unlink($abs);
    }
    rename($tmpDest, $finalDest);
    return $wantExt;
}

/**
 * URL thumbnail ringan (WebP max 800px) di folder _thumb/ untuk kartu daftar & preview.
 * Membuat thumbnail otomatis jika belum ada atau sumber lebih baru.
 */
function thumb_url(string $relImg, int $maxSide = RASTER_THUMB_SIDE): string
{
    $clean = rawurldecode($relImg);
    if (!preg_match('#^(assets/img/.+)/([^/]+)\.(jpg|jpeg|png|webp)$#i', $clean, $m)) {
        return $relImg;
    }
    if (str_contains($clean, '/_thumb/')) {
        return $relImg;
    }
    $srcAbs = ROOT . '/' . $clean;
    if (!is_file($srcAbs)) {
        return $relImg;
    }
    $ext = strtolower($m[3]);
    [$w, $h] = @getimagesize($srcAbs) ?: [0, 0];
    if ($w > 0 && max($w, $h) <= $maxSide && $ext === 'webp' && filesize($srcAbs) <= 90 * 1024) {
        return $relImg;
    }
    if (!function_exists('imagewebp')) {
        return $relImg;
    }
    $dir      = $m[1];
    $baseName = $m[2] . '.' . $m[3];
    $thumbDir = ROOT . '/' . $dir . '/_thumb';
    $thumbAbs = $thumbDir . '/' . $baseName . '.webp';
    if (!is_file($thumbAbs) || filemtime($thumbAbs) < filemtime($srcAbs)) {
        if (!is_dir($thumbDir)) {
            @mkdir($thumbDir, 0755, true);
        }
        $loaded = gd_load($srcAbs, $ext);
        if (!$loaded) {
            return $relImg;
        }
        [$src] = $loaded;
        $tmp = $thumbAbs . '.tmp-' . bin2hex(random_bytes(3));
        if (!gd_save($src, $tmp, 'webp', $maxSide, 82) || !is_file($tmp) || filesize($tmp) === 0) {
            @unlink($tmp);
            return $relImg;
        }
        @chmod($tmp, 0644);
        rename($tmp, $thumbAbs);
    }
    return $dir . '/_thumb/' . rawurlencode($baseName . '.webp');
}

/** Hapus thumbnail yatim di _thumb/ yang gambar aslinya sudah tidak ada. */
function prune_thumbs(string $absDir): void
{
    $thumbDir = rtrim($absDir, '/') . '/_thumb';
    if (!is_dir($thumbDir)) {
        return;
    }
    $left = 0;
    foreach (scandir($thumbDir) ?: [] as $f) {
        if ($f === '.' || $f === '..') {
            continue;
        }
        $tPath = "$thumbDir/$f";
        if (!is_file($tPath)) {
            continue;
        }
        $origName = str_ends_with($f, '.webp') ? substr($f, 0, -5) : '';
        if ($origName === '' || !is_file("$absDir/$origName")) {
            @unlink($tPath);
        } else {
            $left++;
        }
    }
    if ($left === 0) {
        @rmdir($thumbDir);
    }
}
