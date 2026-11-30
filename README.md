# Vexa Asistan

Kişisel asistan: sohbet, plan, alışkanlık takibi ve hafıza. PHP 8.2, paylaşımlı hosting, veritabanı yok (veriler `data/` klasöründe), telefona uygulama olarak eklenebilir (PWA).

## İlk kurulum
1. `vexa-asistan-vX.Y.Z.zip` dosyasını hostingde uygulamanın duracağı klasöre (ör. `public_html` ya da `public_html/vexa`) yükle ve **orada aç** (cPanel > Dosya Yöneticisi > Extract).
2. Tarayıcıda o adresi aç, `install.php` kendiliğinden gelir. Hitap adını, şifreni ve saat dilimini gir.
3. Ayarlar > Yapay zekâ: sağlayıcıyı seç, API anahtarını yapıştır, "Modelleri getir" ile modeli seç, "Bağlantıyı test et".
4. Telefonda: Safari (iPhone) > Paylaş > **Ana Ekrana Ekle**; Chrome (Android) > menü > **Uygulamayı yükle**. HTTPS gerekir.

## Güncelleme
Ayarlar > Güncelleme bölümünden yeni sürümün zip dosyasını ve şifreni gir. Önce otomatik yedek alınır, `data/` klasörüne dokunulmaz. Sorun çıkarsa "Son yedeğe geri dön".

## Sağlayıcılar
Bildirimler: Ayarlar > Bildirimler (telefonda ana ekrandan açılmış uygulama gerekir). Cron: Ayarlar > Cron'daki komut DirectAdmin > Cron Jobs'a 5 dakikada bir (*/5) eklenir.

Claude (Anthropic), Gemini, Grok (xAI), Groq, DeepSeek, OpenRouter, NVIDIA ve OpenAI uyumlu özel adres. Ayarlar'da sıralı liste: ilki hata verirse sıradakine geçilir. İki veya daha fazlası varsa sohbette "Tartıştır" düğmesi hepsine sorup sonucu birleştirir.

## Geliştirme
- Paket üretmek: `tools/build.sh` → `dist/vexa-asistan-vX.Y.Z.zip` (sürüm `app/version.php` içinde).
- Veri biçimi değişiklikleri: `app/migrations/0001_ad.php` (çağrılabilir fonksiyon döndürür, bir kez çalışır).
