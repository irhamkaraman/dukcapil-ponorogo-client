# Evaluasi Intent Recognition – Chatbot DUKCAPIL

## Isi
- `app/Services/Nlp/EnhancedIntentMatcher.php` – mesin intent yang diperbaiki, 3 komponen bisa dinyalakan/dimatikan:
  N = normalisasi kata tidak baku, S = stemming Sastrawi, F = skor berbasis token.
- `app/Console/Commands/EvaluateNlp.php` – perintah `php artisan nlp:evaluate`.
- `app/Services/ChatBotService.php` – opsi memakai mesin baru (NlpConfig `nlp_engine` = `enhanced`; bawaan tetap `original`).
- `storage/app/nlp-eval/dataset_contoh.csv` – 153 kalimat contoh berlabel (SINTETIS, untuk menguji alat; bukan data penelitian).
- `storage/app/nlp-eval/results/` – hasil: summary.csv, threshold_sweep.csv, predictions.csv, confusion_<varian>.csv.

## Cara menjalankan
```bash
composer require sastrawi/sastrawi:^1.2
php artisan nlp:evaluate storage/app/nlp-eval/dataset_contoh.csv
php artisan nlp:evaluate data_asli.csv --variants=baseline,N+S+F --threshold=0.5
```
Format CSV: kolom `text,intent`. Pakai label `unknown` untuk pertanyaan di luar layanan.

## Mengaktifkan mesin baru di aplikasi
```bash
php artisan tinker --execute='App\Models\NlpConfig::setValue("nlp_engine","enhanced","string","algorithm");'
```

## Catatan metodologi
- `baseline` = ChatBotService::detectIntent() asli tanpa perubahan (ambang 0,3).
- Dataset contoh dipakai sebagai data pengembangan. Angka untuk naskah harus dari data uji terpisah
  berisi pertanyaan warga asli yang dilabeli 2 anotator, dan desain mesin dibekukan sebelum data uji dibuka.
