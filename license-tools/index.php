<?php

declare(strict_types=1);

/**
 * Vendor-only Web UI: Generator & Verifikator Lisensi Ed25519.
 * Jalankan lokal:
 *   /Users/godboy/Library/FlyEnv/app/static-php-8.4.21/bin/php -S 127.0.0.1:9000 -t license-tools
 * Lalu buka: http://127.0.0.1:9000
 *
 * JANGAN PERNAH menyertakan folder `license-tools/` ke installer pembeli!
 */

$remoteAddr = $_SERVER['REMOTE_ADDR'] ?? '';
if (! in_array($remoteAddr, ['127.0.0.1', '::1', 'localhost'], true)) {
    http_response_code(403);
    exit('Akses hanya diizinkan dari 127.0.0.1 (PC vendor lokal).');
}

if (! extension_loaded('sodium')) {
    http_response_code(500);
    exit("Ekstensi PHP 'sodium' tidak aktif.");
}

$dir = __DIR__;
$privPath = $dir.'/private.key';
$pubPath = $dir.'/public.key';
$logPath = $dir.'/issued-licenses.log';

function b64uEncode(string $bytes): string
{
    return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
}

function b64uDecode(string $input): string|false
{
    $rem = strlen($input) % 4;
    if ($rem) {
        $input .= str_repeat('=', 4 - $rem);
    }

    return base64_decode(strtr($input, '-_', '+/'), true);
}

function h(string $v): string
{
    return htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

$activeTab = $_POST['tab'] ?? $_GET['tab'] ?? 'issue';
$error = '';
$success = '';
$generated = null;
$verifyResult = null;

// Handle POST actions
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $action = $_POST['action'] ?? '';

    if ($action === 'generate_keys') {
        $kp = sodium_crypto_sign_keypair();
        file_put_contents($privPath, base64_encode(sodium_crypto_sign_secretkey($kp))."\n");
        @chmod($privPath, 0600);
        file_put_contents($pubPath, base64_encode(sodium_crypto_sign_publickey($kp))."\n");
        $success = 'Pasangan kunci Ed25519 baru berhasil dibuat.';
    } elseif ($action === 'issue') {
        $activeTab = 'issue';
        if (! file_exists($privPath)) {
            $error = 'private.key belum ditemukan. Buat pasangan kunci terlebih dahulu.';
        } else {
            $deviceId = strtoupper(preg_replace('/\s+/', '', (string) ($_POST['device_id'] ?? '')));
            $customer = trim((string) ($_POST['customer'] ?? ''));
            $edition = trim((string) ($_POST['edition'] ?? 'v1')) ?: 'v1';
            $maxTerminals = max(1, (int) ($_POST['max_terminals'] ?? 1));
            $licenseType = (string) ($_POST['license_type'] ?? 'lifetime');
            $expires = $licenseType === 'timed' ? trim((string) ($_POST['expires_at'] ?? '')) : null;
            $note = trim((string) ($_POST['note'] ?? ''));

            if ($deviceId === '' || $customer === '') {
                $error = 'Device ID dan Nama Toko / Pembeli wajib diisi.';
            } elseif ($expires !== null && ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $expires)) {
                $error = 'Tanggal masa berlaku harus dipilih (format YYYY-MM-DD).';
            } else {
                $secretKey = base64_decode(trim((string) file_get_contents($privPath)), true);
                if ($secretKey === false || strlen($secretKey) !== SODIUM_CRYPTO_SIGN_SECRETKEYBYTES) {
                    $error = 'Format private.key tidak valid.';
                } else {
                    $payload = [
                        'device_id' => $deviceId,
                        'customer' => $customer,
                        'edition' => $edition,
                        'max_terminals' => $maxTerminals,
                        'issued_at' => date('Y-m-d'),
                        'expires_at' => $expires,
                    ];
                    $payloadJson = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
                    $sig = sodium_crypto_sign_detached($payloadJson, $secretKey);
                    $code = b64uEncode($payloadJson).'.'.b64uEncode($sig);

                    $logEntry = json_encode([
                        'timestamp' => date(DATE_ATOM),
                        'device_id' => $deviceId,
                        'customer' => $customer,
                        'edition' => $edition,
                        'expires_at' => $expires,
                        'note' => $note !== '' ? $note : null,
                        'code' => $code,
                    ], JSON_UNESCAPED_UNICODE);
                    file_put_contents($logPath, $logEntry."\n", FILE_APPEND);

                    $generated = [
                        'code' => $code,
                        'payload' => $payload,
                        'note' => $note,
                    ];
                    $success = "Kode aktivasi untuk {$customer} berhasil dibuat.";
                }
            }
        }
    } elseif ($action === 'verify') {
        $activeTab = 'verify';
        $codeInput = trim((string) ($_POST['verify_code'] ?? ''));
        if (! file_exists($pubPath)) {
            $error = 'public.key belum ditemukan.';
        } elseif ($codeInput === '') {
            $error = 'Tempel kode aktivasi yang ingin diverifikasi.';
        } else {
            $publicKey = base64_decode(trim((string) file_get_contents($pubPath)), true);
            $parts = explode('.', $codeInput);
            if (count($parts) !== 2) {
                $verifyResult = ['valid' => false, 'reason' => 'Format kode salah (harus terdiri dari payload.signature).'];
            } else {
                $payloadBytes = b64uDecode($parts[0]);
                $sig = b64uDecode($parts[1]);
                if ($payloadBytes === false || $sig === false || strlen($sig) !== SODIUM_CRYPTO_SIGN_BYTES) {
                    $verifyResult = ['valid' => false, 'reason' => 'Encoding base64url atau panjang tanda tangan rusak.'];
                } elseif (! sodium_crypto_sign_verify_detached($sig, $payloadBytes, $publicKey)) {
                    $verifyResult = ['valid' => false, 'reason' => 'Tanda tangan Ed25519 TIDAK cocok (kode palsu atau diubah).'];
                } else {
                    $verifyResult = [
                        'valid' => true,
                        'payload' => json_decode($payloadBytes, true),
                    ];
                }
            }
        }
    }
}

$hasKeys = file_exists($privPath) && file_exists($pubPath);
$publicKeyText = $hasKeys ? trim((string) file_get_contents($pubPath)) : '';

// Load history
$history = [];
if (file_exists($logPath)) {
    $lines = file($logPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
    foreach (array_reverse($lines) as $line) {
        $decoded = json_decode($line, true);
        if (is_array($decoded)) {
            $history[] = $decoded;
        }
    }
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <title>Vendor License Studio — Ed25519 POS</title>
  <style>
    :root {
      --primary: #22C55E;
      --primary-ink: #052E16;
      --primary-text: #15803D;
      --primary-soft: #DCFCE7;
      --accent: #FF8A1F;
      --accent-ink: #2A1300;
      --danger: #B3261E;
      --danger-soft: #FEE2E2;
      --bg: #FFFFFF;
      --surface: #F7FAF8;
      --border: #E0E8E3;
      --text: #17211B;
      --muted: #56655C;
    }
    * { box-sizing: border-box; margin: 0; padding: 0; }
    body {
      font-family: 'Plus Jakarta Sans', -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif;
      background: var(--surface);
      color: var(--text);
      font-size: 14px;
      line-height: 1.5;
      min-height: 100vh;
    }
    .topbar {
      background: var(--bg);
      border-bottom: 1px solid var(--border);
      padding: 14px 24px;
      display: flex;
      align-items: center;
      justify-content: space-between;
      gap: 12px;
      flex-wrap: wrap;
    }
    .brand { display: flex; align-items: center; gap: 12px; }
    .logo {
      width: 40px; height: 40px; border-radius: 12px;
      background: var(--primary); color: var(--primary-ink);
      display: grid; place-items: center; font-weight: 800; font-size: 18px;
    }
    .title { font-size: 18px; font-weight: 800; letter-spacing: -0.02em; }
    .sub { font-size: 12px; color: var(--muted); font-weight: 600; }
    .badge {
      display: inline-flex; align-items: center; gap: 6px;
      padding: 6px 12px; border-radius: 999px; font-size: 12px; font-weight: 800;
    }
    .badge-ok { background: var(--primary-soft); color: var(--primary-text); }
    .badge-warn { background: #FFF7ED; color: var(--accent-ink); border: 1px solid #FDBA74; }
    .badge-err { background: var(--danger-soft); color: var(--danger); }

    .container { max-width: 980px; margin: 24px auto; padding: 0 18px 40px; }

    .tabs { display: flex; gap: 8px; margin-bottom: 18px; flex-wrap: wrap; }
    .tab {
      height: 40px; padding: 0 18px; border-radius: 999px;
      border: 1.5px solid var(--border); background: var(--bg);
      font-size: 14px; font-weight: 600; color: var(--muted);
      cursor: pointer; text-decoration: none; display: inline-flex; align-items: center; gap: 6px;
    }
    .tab.active {
      background: var(--primary-soft); border-color: var(--primary);
      color: var(--primary-text); font-weight: 800;
    }

    .card {
      background: var(--bg); border: 1px solid var(--border);
      border-radius: 20px; padding: 20px; margin-bottom: 16px;
    }

    .grid-2 { display: grid; grid-template-columns: 1fr 1fr; gap: 14px; }
    @media (max-width: 700px) { .grid-2 { grid-template-columns: 1fr; } }

    .field { display: flex; flex-direction: column; gap: 6px; margin-bottom: 14px; }
    label { font-size: 12px; font-weight: 800; color: var(--muted); }
    input, select, textarea {
      width: 100%; border: 1.5px solid var(--border); border-radius: 10px;
      padding: 0 12px; font-family: inherit; font-size: 14px; font-weight: 600;
      background: var(--bg); color: var(--text);
    }
    input, select { height: 44px; }
    select {
      appearance: none; -webkit-appearance: none;
      padding-right: 36px;
      background-image: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='16' height='16' viewBox='0 0 24 24' fill='none' stroke='%2356655C' stroke-width='2.4' stroke-linecap='round' stroke-linejoin='round'%3E%3Cpath d='m6 9 6 6 6-6'/%3E%3C/svg%3E");
      background-repeat: no-repeat; background-position: right 12px center;
    }
    textarea { padding: 12px; min-height: 92px; resize: vertical; font-family: ui-monospace, SFMono-Regular, Menlo, monospace; font-size: 13px; }
    input:focus, select:focus, textarea:focus { outline: 3px solid rgba(34, 197, 94, 0.25); border-color: var(--primary); }

    .btn {
      height: 44px; padding: 0 20px; border-radius: 999px; border: none;
      font-family: inherit; font-size: 14px; font-weight: 800; cursor: pointer;
      display: inline-flex; align-items: center; justify-content: center; gap: 8px;
    }
    .btn-sm { height: 34px; padding: 0 14px; font-size: 12px; }
    .btn-primary { background: var(--primary); color: var(--primary-ink); }
    .btn-soft { background: var(--primary-soft); color: var(--primary-text); }
    .btn-outline { background: var(--bg); border: 1.5px solid var(--border); color: var(--text); }
    .btn:hover { filter: brightness(0.96); }

    .alert {
      padding: 12px 16px; border-radius: 14px; margin-bottom: 16px; font-weight: 600;
    }
    .alert-ok { background: var(--primary-soft); color: var(--primary-ink); border: 1px solid var(--primary); }
    .alert-err { background: var(--danger-soft); color: var(--danger); border: 1px solid #FCA5A5; }

    .code-box {
      background: var(--surface); border: 1.5px solid var(--primary);
      border-radius: 14px; padding: 14px; word-break: break-all;
      font-family: ui-monospace, SFMono-Regular, Menlo, monospace; font-size: 13px;
      margin: 10px 0 14px;
    }

    .table-wrap { overflow-x: auto; border: 1px solid var(--border); border-radius: 14px; }
    table { width: 100%; border-collapse: collapse; font-size: 13px; }
    th, td { padding: 10px 12px; text-align: left; border-bottom: 1px solid var(--border); }
    th { background: var(--surface); font-size: 11px; font-weight: 800; color: var(--muted); text-transform: uppercase; }
    tr:last-child td { border-bottom: none; }
    .mono { font-family: ui-monospace, SFMono-Regular, Menlo, monospace; }
  </style>
</head>
<body>
  <header class="topbar">
    <div class="brand">
      <div class="logo">🔑</div>
      <div>
        <div class="title">Vendor License Studio</div>
        <div class="sub">Generator &amp; Verifikator Kode Aktivasi Ed25519 (Khusus Vendor · 127.0.0.1)</div>
      </div>
    </div>
    <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;">
      <?php if ($hasKeys): ?>
        <span class="badge badge-ok">● Ed25519 Keypair Siap</span>
      <?php else: ?>
        <span class="badge badge-err">● Keypair Belum Dibuat</span>
      <?php endif; ?>
      <span class="badge badge-warn">Jangan sertakan ke installer pembeli</span>
    </div>
  </header>

  <main class="container">
    <?php if ($error !== ''): ?>
      <div class="alert alert-err"><?= h($error) ?></div>
    <?php endif; ?>
    <?php if ($success !== ''): ?>
      <div class="alert alert-ok"><?= h($success) ?></div>
    <?php endif; ?>

    <!-- Public Key Info Bar -->
    <div class="card" style="padding:14px 18px;display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap;">
      <?php if ($hasKeys): ?>
        <div style="min-width:0;flex:1;">
          <div class="sub">Public Key untuk file <code>.env</code> aplikasi pembeli:</div>
          <div class="mono" style="font-size:12px;font-weight:700;word-break:break-all;margin-top:2px;" id="pubKeyLine">POS_LICENSE_PUBLIC_KEY=<?= h($publicKeyText) ?></div>
        </div>
        <button type="button" class="btn btn-sm btn-soft" onclick="copyText(document.getElementById('pubKeyLine').textContent, this)">Salin .env</button>
      <?php else: ?>
        <div>
          <div style="font-weight:800;">Pasangan kunci Ed25519 belum dibuat</div>
          <div class="sub">Buat sekali saja, lalu tanam Public Key ke aplikasi sebelum merilis installer.</div>
        </div>
        <form method="post">
          <input type="hidden" name="action" value="generate_keys" />
          <button type="submit" class="btn btn-primary">Buat Keypair Ed25519</button>
        </form>
      <?php endif; ?>
    </div>

    <!-- Navigation Tabs -->
    <div class="tabs">
      <a class="tab <?= $activeTab === 'issue' ? 'active' : '' ?>" href="?tab=issue">Terbitkan Lisensi</a>
      <a class="tab <?= $activeTab === 'verify' ? 'active' : '' ?>" href="?tab=verify">Verifikasi Kode</a>
      <a class="tab <?= $activeTab === 'history' ? 'active' : '' ?>" href="?tab=history">Riwayat Terbit (<?= count($history) ?>)</a>
    </div>

    <!-- TAB 1: ISSUE LICENSE -->
    <?php if ($activeTab === 'issue'): ?>
      <?php if ($generated): ?>
        <?php
          $expLabel = $generated['payload']['expires_at'] ?: 'Seumur hidup (Beli Putus)';
          $waMsg = "Halo {$generated['payload']['customer']},\n\nBerikut kode aktivasi lisensi POS Desktop Anda:\nDevice ID: {$generated['payload']['device_id']}\nBerlaku: {$expLabel}\n\nKode Aktivasi:\n{$generated['code']}\n\nCara aktivasi: Buka Pengaturan -> Lisensi -> tempel kode di atas -> klik Aktifkan Lisensi.";
        ?>
        <div class="card" style="border-color:var(--primary);">
          <div style="display:flex;justify-content:space-between;align-items:center;gap:10px;flex-wrap:wrap;">
            <div>
              <div class="title" style="color:var(--primary-text);">Kode Aktivasi Siap Dikirim</div>
              <div class="sub">
                <?= h($generated['payload']['customer']) ?> · Device ID <strong class="mono"><?= h($generated['payload']['device_id']) ?></strong> · <?= h($expLabel) ?>
              </div>
            </div>
            <span class="badge badge-ok">Ed25519 Signed</span>
          </div>

          <div class="code-box" id="generatedCode"><?= h($generated['code']) ?></div>
          <textarea id="waTemplate" style="display:none;"><?= h($waMsg) ?></textarea>

          <div style="display:flex;gap:10px;flex-wrap:wrap;">
            <button type="button" class="btn btn-primary" onclick="copyText(document.getElementById('generatedCode').textContent, this)">Salin Kode Aktivasi</button>
            <button type="button" class="btn btn-soft" onclick="copyText(document.getElementById('waTemplate').value, this)">Salin Pesan WhatsApp</button>
          </div>
        </div>
      <?php endif; ?>

      <form class="card" method="post">
        <input type="hidden" name="action" value="issue" />
        <input type="hidden" name="tab" value="issue" />

        <div class="grid-2">
          <div class="field">
            <label for="device_id">Device ID Pembeli (16 karakter) *</label>
            <input
              id="device_id"
              name="device_id"
              class="mono"
              required
              placeholder="Contoh: 2BE8405598CF3835"
              value="<?= h((string) ($_POST['device_id'] ?? '')) ?>"
              style="text-transform:uppercase;"
            />
          </div>
          <div class="field">
            <label for="customer">Nama Toko / Pembeli *</label>
            <input
              id="customer"
              name="customer"
              required
              placeholder="Contoh: Minimarket Berkah Jaya"
              value="<?= h((string) ($_POST['customer'] ?? '')) ?>"
            />
          </div>
        </div>

        <div class="grid-2">
          <div class="field">
            <label for="edition">Edisi Produk</label>
            <select id="edition" name="edition">
              <option value="v1">POS Desktop v1 (Standar)</option>
              <option value="v1-lan">POS Multi-Kasir LAN</option>
            </select>
          </div>

          <div class="field">
            <label for="max_terminals">Maksimal Terminal / Kasir</label>
            <input id="max_terminals" name="max_terminals" type="number" min="1" max="50" value="<?= h((string) ($_POST['max_terminals'] ?? '3')) ?>" />
          </div>
        </div>

        <div class="field">
          <label for="license_type">Model Masa Berlaku</label>
          <select id="license_type" name="license_type" onchange="toggleExpiry()">
            <option value="lifetime">Seumur Hidup (Beli Putus)</option>
            <option value="timed">Berbatas Waktu (Langganan)</option>
          </select>
        </div>

        <div id="expiryRow" class="field" style="display:none;">
          <label for="expires_at">Berlaku Hingga</label>
          <div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center;">
            <input id="expires_at" name="expires_at" type="date" style="max-width:220px;" value="<?= date('Y-m-d', strtotime('+1 year')) ?>" />
            <button type="button" class="btn btn-sm btn-outline" onclick="setExpiryDays(30)">+30 Hari</button>
            <button type="button" class="btn btn-sm btn-outline" onclick="setExpiryDays(180)">+6 Bulan</button>
            <button type="button" class="btn btn-sm btn-outline" onclick="setExpiryDays(365)">+1 Tahun</button>
          </div>
        </div>

        <div class="field">
          <label for="note">Catatan Internal Vendor (opsional — tidak masuk ke kode)</label>
          <input id="note" name="note" placeholder="Mis. WA 0812xxx · Transfer BCA · atau Pindah dari XFER-..." value="<?= h((string) ($_POST['note'] ?? '')) ?>" />
        </div>

        <button type="submit" class="btn btn-primary" <?= $hasKeys ? '' : 'disabled' ?>>Buat Kode Aktivasi</button>
      </form>

    <!-- TAB 2: VERIFY -->
    <?php elseif ($activeTab === 'verify'): ?>
      <form class="card" method="post">
        <input type="hidden" name="action" value="verify" />
        <input type="hidden" name="tab" value="verify" />
        <div class="field">
          <label for="verify_code">Tempel Kode Aktivasi untuk Dicek Keasliannya</label>
          <textarea id="verify_code" name="verify_code" required placeholder="eyJkZXZpY2VfaWQi..."><?= h((string) ($_POST['verify_code'] ?? '')) ?></textarea>
        </div>
        <button type="submit" class="btn btn-primary">Verifikasi Tanda Tangan Ed25519</button>
      </form>

      <?php if ($verifyResult !== null): ?>
        <div class="card" style="border-color:<?= $verifyResult['valid'] ? 'var(--primary)' : 'var(--danger)' ?>;">
          <?php if ($verifyResult['valid']): ?>
            <span class="badge badge-ok" style="margin-bottom:10px;">✓ VALID — Tanda Tangan Asli</span>
            <pre class="code-box" style="white-space:pre-wrap;"><?= h(json_encode($verifyResult['payload'], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)) ?></pre>
          <?php else: ?>
            <span class="badge badge-err" style="margin-bottom:8px;">✕ TIDAK VALID</span>
            <div style="color:var(--danger);font-weight:600;"><?= h($verifyResult['reason']) ?></div>
          <?php endif; ?>
        </div>
      <?php endif; ?>

    <!-- TAB 3: HISTORY -->
    <?php else: ?>
      <div class="card">
        <div class="field" style="max-width:340px;">
          <input id="histSearch" type="text" placeholder="Cari nama toko, Device ID, atau catatan..." oninput="filterHistory()" />
        </div>
        <div class="table-wrap">
          <table id="histTable">
            <thead>
              <tr>
                <th>Waktu</th>
                <th>Pelanggan</th>
                <th>Device ID</th>
                <th>Edisi</th>
                <th>Berlaku</th>
                <th>Catatan</th>
                <th>Aksi</th>
              </tr>
            </thead>
            <tbody>
              <?php if (empty($history)): ?>
                <tr><td colspan="7" style="text-align:center;color:var(--muted);padding:20px;">Belum ada lisensi yang diterbitkan.</td></tr>
              <?php else: ?>
                <?php foreach ($history as $row): ?>
                  <tr>
                    <td class="mono"><?= h(date('d M Y H:i', strtotime((string) ($row['timestamp'] ?? 'now')))) ?></td>
                    <td style="font-weight:700;"><?= h((string) ($row['customer'] ?? '-')) ?></td>
                    <td class="mono"><?= h((string) ($row['device_id'] ?? '-')) ?></td>
                    <td><?= h((string) ($row['edition'] ?? 'v1')) ?></td>
                    <td><?= h($row['expires_at'] ? (string) $row['expires_at'] : 'Seumur hidup') ?></td>
                    <td><?= h((string) ($row['note'] ?? '-')) ?></td>
                    <td>
                      <?php if (! empty($row['code'])): ?>
                        <button type="button" class="btn btn-sm btn-soft" data-code="<?= h((string) $row['code']) ?>" onclick="copyText(this.dataset.code, this)">Salin Kode</button>
                      <?php else: ?>
                        <span class="sub">CLI</span>
                      <?php endif; ?>
                    </td>
                  </tr>
                <?php endforeach; ?>
              <?php endif; ?>
            </tbody>
          </table>
        </div>
      </div>
    <?php endif; ?>
  </main>

  <script>
    function toggleExpiry() {
      const sel = document.getElementById('license_type');
      const row = document.getElementById('expiryRow');
      if (sel && row) row.style.display = sel.value === 'timed' ? 'flex' : 'none';
    }
    function setExpiryDays(days) {
      const d = new Date(Date.now() + days * 86400000);
      document.getElementById('expires_at').value = d.toISOString().slice(0, 10);
    }
    function copyText(text, btn) {
      navigator.clipboard.writeText(text).then(() => {
        const old = btn.textContent;
        btn.textContent = 'Tersalin ✓';
        setTimeout(() => (btn.textContent = old), 1600);
      });
    }
    function filterHistory() {
      const q = (document.getElementById('histSearch').value || '').toLowerCase();
      document.querySelectorAll('#histTable tbody tr').forEach((tr) => {
        tr.style.display = tr.textContent.toLowerCase().includes(q) ? '' : 'none';
      });
    }
  </script>
</body>
</html>
