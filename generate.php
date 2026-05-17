<?php
/**
 * ============================================================
 *  generate.php  —  Handwriting Generator Backend
 *  Menerima POST dari frontend, merender teks ke atas gambar
 *  kertas buku tulis menggunakan PHP GD Library.
 * ============================================================
 */

// ── Konfigurasi awal ─────────────────────────────────────────
header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');
error_reporting(0); // Matikan error output ke browser

// ── Validasi request ─────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    jsonError('Hanya metode POST yang diizinkan.');
}

$text = trim($_POST['text'] ?? '');
if ($text === '') {
    jsonError('Teks tidak boleh kosong.');
}

// ── Input tambahan (opsional) ─────────────────────────────────
$nama    = trim($_POST['nama']    ?? '');
$tanggal = trim($_POST['tanggal'] ?? '');

// ── Parameter font & warna dari frontend ─────────────────────
$font_size_input = intval($_POST['font_size'] ?? 20);
$ink_r           = intval($_POST['ink_r']     ?? 0);    // default: hitam
$ink_g           = intval($_POST['ink_g']     ?? 0);
$ink_b           = intval($_POST['ink_b']     ?? 0);

// Clamp nilai aman
$font_size_input = max(14, min(72, $font_size_input));
$ink_r = max(0, min(255, $ink_r));
$ink_g = max(0, min(255, $ink_g));
$ink_b = max(0, min(255, $ink_b));

// ============================================================
//  ★★★  ZONA PRESISI KOORDINAT — SESUAIKAN DI SINI  ★★★
//
//  Cara kalibrasi:
//  1. Generate teks satu baris, lihat apakah teks jatuh
//     tepat di atas garis kertas.
//  2. Naikkan/turunkan $start_y sampai pas.
//  3. Atur $line_height agar setiap baris berikutnya tepat
//     di atas garis berikutnya (ukur jarak garis di foto).
//  4. Atur $start_x agar margin kiri tidak terlalu menempel
//     atau terlalu ke tengah.
//
//  CATATAN: Semua nilai dalam PIXEL relatif terhadap
//  resolusi asli gambar template kertas Anda.
// ============================================================

/**
 * Margin kiri teks dari tepi kiri gambar.
 * Naikkan nilai ini jika teks terlalu ke kiri / terlalu ke kanan.
 * Satuan: pixel (relatif resolusi asli gambar kertas).
 */
$start_x = 80;

/**
 * Posisi Y (vertikal) untuk BARIS PERTAMA.
 * Ini adalah jarak dari tepi ATAS gambar ke baseline teks baris pertama.
 * Sesuaikan hingga teks duduk tepat DI ATAS garis pertama kertas.
 * Satuan: pixel.
 */
$start_y = 180;

/**
 * Jarak antar baris (line height) dalam pixel.
 * Ukur jarak antar garis di foto kertas Anda (dalam pixel resolusi asli),
 * lalu masukkan nilainya di sini.
 * Jika teks "melompat" garis atau menimpa garis berikutnya, sesuaikan nilai ini.
 * Satuan: pixel.
 */
$line_height = 35;

/**
 * Lebar maksimal area teks sebelum dilakukan word-wrap otomatis.
 * Diukur dari $start_x ke batas kanan yang Anda inginkan.
 * Rumus aman: lebar_gambar - $start_x - margin_kanan
 * Satuan: pixel.
 */
$max_width = 1100;

/**
 * Margin bawah — jarak minimum dari tepi bawah gambar.
 * Teks yang melewati batas ini akan dipindah ke halaman baru.
 * Satuan: pixel.
 */
$bottom_margin = 80;

// ── Path file ────────────────────────────────────────────────
/**
 * Path ke gambar template kertas buku tulis Anda.
 * Ganti dengan path yang benar di server Anda.
 * Format yang didukung: JPEG (.jpg/.jpeg) atau PNG (.png)
 */
$template_path = __DIR__ . '/assets/paper-template.jpg';

/**
 * Path ke file font tulisan tangan (.ttf).
 * Download font gratis, misal:
 *   - Caveat (Google Fonts)
 *   - Homemade Apple
 *   - Patrick Hand
 * Letakkan file .ttf di folder assets/ lalu sesuaikan path-nya.
 */
$font_path = __DIR__ . '/assets/handwriting-font.ttf';

// ── Cek dependensi ───────────────────────────────────────────
if (!extension_loaded('gd')) {
    jsonError('PHP GD Library tidak aktif. Aktifkan di php.ini.');
}

if (!file_exists($template_path)) {
    jsonError("Template kertas tidak ditemukan: $template_path — pastikan file ada di folder assets/.");
}

if (!file_exists($font_path)) {
    jsonError("Font TTF tidak ditemukan: $font_path — pastikan file .ttf ada di folder assets/.");
}

// ── Load gambar template ─────────────────────────────────────
$ext = strtolower(pathinfo($template_path, PATHINFO_EXTENSION));
if ($ext === 'png') {
    $template = @imagecreatefrompng($template_path);
} else {
    $template = @imagecreatefromjpeg($template_path);
}

if (!$template) {
    jsonError('Gagal memuat gambar template. Pastikan file tidak rusak.');
}

$img_width  = imagesx($template);
$img_height = imagesy($template);
imagedestroy($template); // Tutup, kita akan buka ulang per halaman

// ── Siapkan teks: gabungkan header nama/tanggal ───────────────
$full_text = '';

if ($nama !== '' || $tanggal !== '') {
    $header_parts = [];
    if ($nama    !== '') $header_parts[] = 'Nama    : ' . $nama;
    if ($tanggal !== '') $header_parts[] = 'Tanggal : ' . $tanggal;
    $full_text = implode("\n", $header_parts) . "\n\n" . $text;
} else {
    $full_text = $text;
}

// ── Word-wrap dan split baris ─────────────────────────────────
/**
 * Fungsi wordwrap berbasis GD: menghitung lebar teks secara
 * akurat menggunakan imagettfbbox() sehingga wrap presisi
 * sesuai lebar piksel, bukan jumlah karakter.
 */
function wrapTextGD(string $text, int $fontSize, string $fontPath, int $maxWidth): array
{
    $paragraphs  = explode("\n", $text);
    $allLines    = [];

    foreach ($paragraphs as $paragraph) {
        if (trim($paragraph) === '') {
            // Enter = baris kosong. Tandai null agar renderer TIDAK loncat
            // garis ekstra. Tanpa ini, Enter menyebabkan skip 2 garis.
            $allLines[] = null;
            continue;
        }

        $words    = explode(' ', $paragraph);
        $line     = '';

        foreach ($words as $word) {
            $testLine = $line === '' ? $word : $line . ' ' . $word;
            $bbox     = imagettfbbox($fontSize, 0, $fontPath, $testLine);
            $lineWidth = abs($bbox[4] - $bbox[0]);

            if ($lineWidth > $maxWidth && $line !== '') {
                $allLines[] = $line;
                $line       = $word;
            } else {
                $line = $testLine;
            }
        }

        if ($line !== '') {
            $allLines[] = $line;
        }
    }

    return $allLines;
}

// Jalankan wrapping
$all_lines = wrapTextGD($full_text, $font_size_input, $font_path, $max_width);

// ── Split ke halaman ─────────────────────────────────────────
/**
 * Hitung berapa baris muat dalam satu halaman.
 * Mulai dari $start_y, setiap baris menambah $line_height,
 * sampai posisi Y mendekati $img_height - $bottom_margin.
 */
$available_height = $img_height - $start_y - $bottom_margin;
$lines_per_page   = max(1, (int) floor($available_height / $line_height));

$pages_lines = array_chunk($all_lines, $lines_per_page);
if (empty($pages_lines)) {
    $pages_lines = [['']];
}

// ── Render setiap halaman ─────────────────────────────────────
$base64_pages = [];

foreach ($pages_lines as $page_lines) {

    // Buat salinan baru dari template untuk setiap halaman
    if ($ext === 'png') {
        $img = @imagecreatefrompng($template_path);
    } else {
        $img = @imagecreatefromjpeg($template_path);
    }

    if (!$img) {
        jsonError('Gagal membuat salinan gambar untuk halaman baru.');
    }

    // Alokasikan warna tinta dari input user
    $ink_color = imagecolorallocate($img, $ink_r, $ink_g, $ink_b);

    // Mulai dari baris pertama di halaman ini
    $current_y = $start_y;

    foreach ($page_lines as $line) {
        if ($line === null) {
            // Baris kosong dari Enter: geser Y ke bawah satu baris
            // agar spasi/enter ikut terhitung dalam hasil gambar.
            $current_y += $line_height;
            continue;
        }

        // ── Tulis teks ke gambar ─────────────────────────────────
        imagettftext(
            $img,
            $font_size_input,   // Ukuran font dalam poin
            0,                  // Sudut (0 = horizontal)
            $start_x,           // Posisi X (margin kiri)
            $current_y,         // Posisi Y (baseline baris ini)
            $ink_color,         // Warna tinta
            $font_path,         // Path file .ttf
            $line               // Teks yang ditulis
        );

        // Pindah ke garis berikutnya setelah menulis
        $current_y += $line_height;
    }

    // ── Encode ke base64 JPEG ────────────────────────────────────
    ob_start();
    imagejpeg($img, null, 92); // Kualitas 92 (0-100)
    $jpeg_data = ob_get_clean();
    imagedestroy($img);

    $base64_pages[] = base64_encode($jpeg_data);
}

// ── Kirim respons JSON ────────────────────────────────────────
echo json_encode([
    'success' => true,
    'pages'   => $base64_pages,
    'info'    => [
        'total_lines'    => count($all_lines),
        'total_pages'    => count($base64_pages),
        'lines_per_page' => $lines_per_page,
        'image_size'     => ['width' => $img_width, 'height' => $img_height],
    ],
]);
exit;

// ── Helper ───────────────────────────────────────────────────
function jsonError(string $msg): void
{
    echo json_encode(['error' => $msg]);
    exit;
}