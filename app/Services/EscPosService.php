<?php

namespace App\Services;

use App\Models\Sale;
use App\Models\Setting;
use App\Models\Shift;
use RuntimeException;
use Symfony\Component\HttpFoundation\IpUtils;

class EscPosService
{
    private const ESC = "\x1B";
    private const GS = "\x1D";

    public function buildReceiptData(Sale $sale, ?int $paperWidthOverride = null): array
    {
        $sale->loadMissing(['items.product', 'payments.paymentMethod', 'customer', 'user', 'terminal']);
        $settings = Setting::allMap();
        $paperWidth = $paperWidthOverride ?: (int) ($settings['printer_paper_width'] ?? 80);
        $cols = $paperWidth <= 58 ? 32 : 48;

        $text = $this->buildReceiptText($sale, $settings, $cols);
        $rawEscPos = $this->buildReceiptEscPosBytes($sale, $settings, $cols, $paperWidth);

        return [
            'sale_number' => $sale->number,
            'paper_width_mm' => $paperWidth,
            'columns' => $cols,
            'store' => [
                'name' => $settings['store_name'] ?? 'TokoKu',
                'address' => $settings['store_address'] ?? '',
                'phone' => $settings['store_phone'] ?? '',
                'logo' => $settings['receipt_logo'] ?? '',
                'footer' => $settings['receipt_footer'] ?? 'Terima kasih atas kunjungan Anda',
            ],
            'text' => $text,
            'escpos_base64' => base64_encode($rawEscPos),
        ];
    }

    /**
     * Build Z-Report (Ringkasan Tutup Shift) text + ESC/POS bytes.
     *
     * @param array<string, mixed> $summary
     * @return array<string, mixed>
     */
    public function buildShiftReportData(Shift $shift, array $summary): array
    {
        $shift->loadMissing('user');
        $settings = Setting::allMap();
        $paperWidth = (int) ($settings['printer_paper_width'] ?? 80);
        $cols = $paperWidth <= 58 ? 32 : 48;
        $hr = str_repeat('-', $cols);

        $lines = [];
        $lines[] = $this->center((string) ($settings['store_name'] ?? 'TokoKu'), $cols);
        $lines[] = $this->center('LAPORAN TUTUP SHIFT (Z-REPORT)', $cols);
        $lines[] = $hr;
        $lines[] = $this->pair('Kasir', (string) ($shift->user?->name ?? '-'), $cols);
        if ($shift->terminal) {
            $lines[] = $this->pair('Terminal', "{$shift->terminal->name} ({$shift->terminal->code})", $cols);
        }
        $lines[] = $this->pair('Buka', $shift->opened_at?->format('d/m/Y H:i') ?? '-', $cols);
        $lines[] = $this->pair('Tutup', ($shift->closed_at ?? now())->format('d/m/Y H:i'), $cols);
        $lines[] = $hr;
        $lines[] = $this->pair('Jumlah Transaksi', (string) ($summary['sales_count'] ?? 0).' nota', $cols);
        $lines[] = $this->pair('Total Penjualan', 'Rp '.$this->fmt((int) ($summary['sales_total'] ?? 0)), $cols);
        $lines[] = $hr;
        $lines[] = 'RINCIAN METODE BAYAR:';
        foreach ($summary['by_payment_method'] ?? [] as $m) {
            $lines[] = $this->pair("{$m['name']} ({$m['count']}x)", $this->fmt((int) $m['total']), $cols);
        }
        $lines[] = $hr;
        $lines[] = 'REKONSILIASI LACI TUNAI:';
        $lines[] = $this->pair('Modal Awal', $this->fmt((int) ($summary['opening_cash'] ?? 0)), $cols);
        $lines[] = $this->pair('Penjualan Tunai', $this->fmt((int) ($summary['cash_sales_net'] ?? 0)), $cols);
        if (($summary['cash_receivables'] ?? 0) > 0) {
            $lines[] = $this->pair('Pelunasan Piutang', '+'.$this->fmt((int) $summary['cash_receivables']), $cols);
        }
        if (($summary['cash_refunds'] ?? 0) > 0) {
            $lines[] = $this->pair('Retur/Void Tunai', '-'.$this->fmt((int) $summary['cash_refunds']), $cols);
        }
        if (($summary['cash_expenses'] ?? 0) > 0) {
            $lines[] = $this->pair('Pengeluaran Kas', '-'.$this->fmt((int) $summary['cash_expenses']), $cols);
        }
        $lines[] = $hr;
        $lines[] = $this->pair('Ekspektasi Laci', 'Rp '.$this->fmt((int) ($summary['expected_cash'] ?? 0)), $cols);
        $lines[] = $this->pair('Fisik Uang Laci', 'Rp '.$this->fmt((int) ($shift->closing_cash ?? 0)), $cols);
        $diff = (int) ($shift->cash_difference ?? 0);
        $diffStr = ($diff > 0 ? '+' : ($diff < 0 ? '-' : '')).'Rp '.$this->fmt(abs($diff));
        $lines[] = $this->pair('Selisih Kas', $diffStr, $cols);
        if (! empty($shift->note)) {
            $lines[] = $hr;
            $lines[] = 'Catatan: '.$shift->note;
        }
        $lines[] = $hr;
        $lines[] = $this->center('Dicetak '.now()->format('d/m/Y H:i'), $cols);

        $text = implode("\n", $lines);

        $buf = self::ESC.'@';
        $buf .= self::ESC.'a'."\x00";
        $buf .= $text."\n\n\n";
        if (($settings['printer_auto_cut'] ?? '1') === '1') {
            $buf .= self::GS.'V'."\x42\x00";
        }

        return [
            'shift_id' => $shift->id,
            'sale_number' => 'Z-REPORT-SHIFT-'.$shift->id,
            'paper_width_mm' => $paperWidth,
            'columns' => $cols,
            'store' => ['logo' => ''],
            'text' => $text,
            'escpos_base64' => base64_encode($buf),
        ];
    }

    public function buildOpenDrawerEscPosBytes(): string
    {
        return self::ESC.'@'.self::ESC.'p'."\x00\x19\xFA";
    }

    /**
     * Detect locally installed printers (Windows Print Spooler or CUPS on macOS/Linux).
     *
     * @return array<int, string>
     */
    public function listAvailablePrinters(): array
    {
        if (app()->runningUnitTests()) {
            return [];
        }

        $printers = [];
        if (PHP_OS_FAMILY === 'Windows') {
            $out = @shell_exec('powershell -NoProfile -Command "Get-Printer | Select-Object -ExpandProperty Name" 2>NUL');
            if (is_string($out)) {
                foreach (preg_split('/\r?\n/', trim($out)) as $line) {
                    $name = trim($line);
                    if ($name !== '') {
                        $printers[] = $name;
                    }
                }
            }
        } else {
            $out = @shell_exec('lpstat -a 2>/dev/null');
            if (is_string($out)) {
                foreach (preg_split('/\r?\n/', trim($out)) as $line) {
                    if (preg_match('/^([^\s]+)\s+accepting/', trim($line), $m)) {
                        $printers[] = $m[1];
                    }
                }
            }
        }

        return array_values(array_unique($printers));
    }

    public function sendRawToPrinter(string $rawBytes, ?string $printerName = null): void
    {
        $printer = $printerName ?: Setting::getValue('printer_name', '');
        if (! $printer) {
            throw new RuntimeException('Printer belum dikonfigurasi pada pengaturan.');
        }

        if (str_starts_with($printer, 'tcp://')) {
            $parts = parse_url($printer);
            $host = (string) ($parts['host'] ?? '');
            $port = (int) ($parts['port'] ?? 0);
            $allowedCidrs = (array) config('pos.allowed_cidrs', [
                '127.0.0.1/32',
                '::1/128',
                '10.0.0.0/8',
                '172.16.0.0/12',
                '192.168.0.0/16',
            ]);

            if ($host === '' || $port < 1 || $port > 65535) {
                throw new RuntimeException('Format alamat printer TCP tidak valid (contoh: tcp://192.168.1.50:9100).');
            }

            if ($host !== 'localhost' && (! filter_var($host, FILTER_VALIDATE_IP) || ! IpUtils::checkIp($host, $allowedCidrs))) {
                throw new RuntimeException('Printer TCP hanya diizinkan pada alamat IP jaringan LAN lokal.');
            }

            $fp = @stream_socket_client("tcp://{$host}:{$port}", $errno, $errstr, 3);
            if (! $fp) {
                throw new RuntimeException("Printer jaringan tidak tersambung ({$errstr}).");
            }
            fwrite($fp, $rawBytes);
            fclose($fp);

            return;
        }

        if (str_starts_with($printer, 'file://')) {
            if (! app()->runningUnitTests()) {
                throw new RuntimeException('Skema file:// tidak diizinkan untuk keamanan printer. Gunakan nama printer lokal atau tcp://IP_LAN:9100.');
            }
            $path = substr($printer, 7);
            if (@file_put_contents($path, $rawBytes) === false) {
                throw new RuntimeException("Gagal menulis ke printer file ({$path}).");
            }

            return;
        }

        if (str_contains($printer, '..') || str_contains($printer, "\0")) {
            throw new RuntimeException('Nama/path printer tidak valid.');
        }

        // On Windows, if user selected a local printer name without path prefix, target \\localhost\PrinterName
        $target = $printer;
        if (PHP_OS_FAMILY === 'Windows' && ! str_starts_with($printer, '\\\\') && ! preg_match('/^[A-Za-z]:\\\\/', $printer)) {
            $target = '\\\\localhost\\'.$printer;
        }

        $fp = @fopen($target, 'wb');
        if (! $fp) {
            throw new RuntimeException("Printer \"{$printer}\" tidak tersambung atau belum di-share di sistem.");
        }
        fwrite($fp, $rawBytes);
        fclose($fp);
    }

    /**
     * Encode PNG/JPG/WebP image data URI or file into ESC/POS GS v 0 monochrome raster bytes.
     */
    public function encodeLogoToEscPos(string $logoDataOrPath, int $paperWidthMm = 80): string
    {
        if (! extension_loaded('gd') || $logoDataOrPath === '') {
            return '';
        }

        $rawImage = null;
        if (str_starts_with($logoDataOrPath, 'data:image/')) {
            $commaPos = strpos($logoDataOrPath, ',');
            if ($commaPos !== false) {
                $rawImage = base64_decode(substr($logoDataOrPath, $commaPos + 1), true) ?: null;
            }
        } elseif (is_file($logoDataOrPath)) {
            $rawImage = @file_get_contents($logoDataOrPath) ?: null;
        }

        if (! $rawImage) {
            return '';
        }

        $src = @imagecreatefromstring($rawImage);
        if (! $src) {
            return '';
        }

        $srcW = imagesx($src);
        $srcH = imagesy($src);
        $maxW = $paperWidthMm <= 58 ? 224 : 320;
        $targetW = min($srcW, $maxW);
        // Align width to multiple of 8 pixels
        $targetW = max(8, (int) (floor($targetW / 8) * 8));
        $targetH = max(8, (int) round($srcH * ($targetW / max(1, $srcW))));
        $targetH = min($targetH, 160);

        $resized = imagecreatetruecolor($targetW, $targetH);
        $white = imagecolorallocate($resized, 255, 255, 255);
        imagefilledrectangle($resized, 0, 0, $targetW, $targetH, $white);
        imagecopyresampled($resized, $src, 0, 0, 0, 0, $targetW, $targetH, $srcW, $srcH);
        imagedestroy($src);

        $bytesPerRow = (int) ($targetW / 8);
        $raster = '';

        for ($y = 0; $y < $targetH; $y++) {
            for ($bx = 0; $bx < $bytesPerRow; $bx++) {
                $byte = 0;
                for ($bit = 0; $bit < 8; $bit++) {
                    $px = ($bx * 8) + $bit;
                    $rgb = imagecolorat($resized, $px, $y);
                    $r = ($rgb >> 16) & 0xFF;
                    $g = ($rgb >> 8) & 0xFF;
                    $b = $rgb & 0xFF;
                    $luminance = (0.299 * $r) + (0.587 * $g) + (0.114 * $b);
                    if ($luminance < 140) {
                        $byte |= (1 << (7 - $bit));
                    }
                }
                $raster .= chr($byte);
            }
        }

        imagedestroy($resized);

        $xL = chr($bytesPerRow & 0xFF);
        $xH = chr(($bytesPerRow >> 8) & 0xFF);
        $yL = chr($targetH & 0xFF);
        $yH = chr(($targetH >> 8) & 0xFF);

        // GS v 0 m xL xH yL yH d1...dk
        return self::ESC.'a'."\x01".self::GS.'v0'."\x00".$xL.$xH.$yL.$yH.$raster."\n";
    }

    /**
     * @param array<string, string|null> $settings
     */
    private function buildReceiptText(Sale $sale, array $settings, int $cols): string
    {
        $lines = [];
        $hr = str_repeat('-', $cols);

        $lines[] = $this->center((string) ($settings['store_name'] ?? 'TokoKu'), $cols);
        if (! empty($settings['store_address'])) {
            $lines[] = $this->center((string) $settings['store_address'], $cols);
        }
        if (! empty($settings['store_phone'])) {
            $lines[] = $this->center('Telp: '.$settings['store_phone'], $cols);
        }

        $lines[] = $hr;
        $lines[] = $this->pair('No: '.$sale->number, ($sale->completed_at ?? $sale->created_at)?->format('d/m/Y H:i') ?? '', $cols);
        $lines[] = $this->pair('Kasir: '.($sale->user?->name ?? '-'), $sale->customer?->name ?? 'Umum', $cols);
        if ($sale->terminal) {
            $lines[] = $this->pair('Terminal: '.$sale->terminal->name, $sale->terminal->code, $cols);
        }
        $lines[] = $hr;

        foreach ($sale->items as $item) {
            $name = $item->product?->name ?? 'Produk';
            $lines[] = mb_substr($name, 0, $cols);
            $left = "{$item->qty} {$item->unit_name} x ".$this->fmt($item->price);
            $right = $this->fmt($item->subtotal);
            $lines[] = $this->pair($left, $right, $cols);
            if ($item->discount > 0) {
                $lines[] = $this->pair('  Diskon item', '-'.$this->fmt($item->discount), $cols);
            }
        }

        $lines[] = $hr;
        $lines[] = $this->pair('Subtotal', $this->fmt($sale->subtotal), $cols);
        if ($sale->discount > 0) {
            $lines[] = $this->pair('Diskon', '-'.$this->fmt($sale->discount), $cols);
        }
        if ($sale->tax > 0) {
            $lines[] = $this->pair("PPN ({$sale->tax_rate}%)", $this->fmt($sale->tax), $cols);
        }
        if ($sale->rounding !== 0) {
            $sign = $sale->rounding > 0 ? '+' : '-';
            $lines[] = $this->pair('Pembulatan', $sign.$this->fmt(abs($sale->rounding)), $cols);
        }
        $lines[] = $this->pair('TOTAL', 'Rp '.$this->fmt($sale->total), $cols);
        $lines[] = $hr;

        foreach ($sale->payments as $p) {
            $lines[] = $this->pair($p->paymentMethod?->name ?? 'Bayar', $this->fmt($p->amount), $cols);
        }
        $lines[] = $this->pair('Kembalian', 'Rp '.$this->fmt($sale->change_amount), $cols);
        $lines[] = $hr;

        $footer = trim((string) ($settings['receipt_footer'] ?? 'Terima kasih atas kunjungan Anda'));
        if ($footer !== '') {
            foreach (explode("\n", $footer) as $fl) {
                $lines[] = $this->center(trim($fl), $cols);
            }
        }

        return implode("\n", $lines);
    }

    /**
     * @param array<string, string|null> $settings
     */
    private function buildReceiptEscPosBytes(Sale $sale, array $settings, int $cols, int $paperWidthMm): string
    {
        $buf = self::ESC.'@';
        if (! empty($settings['receipt_logo'])) {
            $buf .= $this->encodeLogoToEscPos((string) $settings['receipt_logo'], $paperWidthMm);
        }
        $buf .= self::ESC.'a'."\x00";
        $buf .= $this->buildReceiptText($sale, $settings, $cols)."\n\n\n";

        if (($settings['printer_auto_cut'] ?? '1') === '1') {
            $buf .= self::GS.'V'."\x42\x00";
        }

        $hasCash = $sale->payments->contains(fn ($p) => $p->paymentMethod?->type === 'cash');
        if ($hasCash && ($settings['printer_open_drawer'] ?? '1') === '1') {
            $buf .= self::ESC.'p'."\x00\x19\xFA";
        }

        return $buf;
    }

    private function fmt(int $amount): string
    {
        return number_format($amount, 0, ',', '.');
    }

    private function center(string $text, int $cols): string
    {
        $len = mb_strlen($text);
        if ($len >= $cols) {
            return mb_substr($text, 0, $cols);
        }
        $pad = (int) floor(($cols - $len) / 2);

        return str_repeat(' ', $pad).$text;
    }

    private function pair(string $left, string $right, int $cols): string
    {
        $space = max(1, $cols - mb_strlen($left) - mb_strlen($right));

        return $left.str_repeat(' ', $space).$right;
    }
}
