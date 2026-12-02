# Trigger Otomasi Video n8n (Siap Upload cPanel)

## Cara Upload ke cPanel
1. Zip seluruh isi folder `n8n-video-trigger` (atau upload langsung `index.html` dan `trigger.php` ke `public_html/` atau subfolder di cPanel File Manager).
2. Di workflow n8n **Agent Generate Video AI**, tambahkan/ganti trigger-nya dengan node **Webhook** (Method: `POST`, Respond: `Immediately`), lalu **Publish/Activate** workflow-nya.
3. Buka halaman web yang sudah diupload di cPanel, masukkan **URL Webhook Production** dari n8n, lalu klik **Jalankan Otomasi Video**.

## Catatan
- `trigger.php` bertindak sebagai proxy server-side agar tidak terkena blokir CORS di browser.
