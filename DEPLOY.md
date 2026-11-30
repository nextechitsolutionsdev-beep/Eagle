# رفع Eagle على سيرفر Hostinger KVM

الخطوات دي لـ Ubuntu (ده الافتراضي في Hostinger). كل أمر بيتكتب في الـ SSH كـ `root`.
السيستم محتاج 3 حاجات: **nginx** و **PHP-FPM** و **MySQL**. لو السيستم التاني عندك شغال بيهم، هتستخدم نفس اللي موجود.

## 1. اتأكد إيه اللي موجود على السيرفر

```bash
nginx -v; apache2 -v; php -v; mysql --version
```

- لو nginx مش موجود ومفيش Apache: `apt install -y nginx`
- لو **Apache** هو اللي شغال (مش nginx): كلّم Claude وقوله، هيديك إعداد Apache بدل nginx.
- لو PHP مش موجود: `apt install -y php-fpm php-mysql`
- لو MySQL مش موجود: `apt install -y mysql-server` (أو MariaDB، الاتنين شغالين)

ولو PHP موجود، اتأكد إن فيه `pdo_mysql`:
```bash
php -m | grep pdo_mysql || apt install -y php-mysql
```

## 2. الداتابيز

```bash
mysql -u root -p
```
جوه MySQL (غيّر الباسورد لباسورد قوي):
```sql
CREATE DATABASE eagle CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER 'eagle'@'localhost' IDENTIFIED BY 'باسورد-قوي-هنا';
GRANT SELECT, INSERT, UPDATE, DELETE ON eagle.* TO 'eagle'@'localhost';
EXIT;
```
المستخدم `eagle` ليه صلاحية على داتابيز `eagle` بس، ومش هيقدر يلمس داتابيز السيستم التاني.

## 3. الملفات

```bash
mkdir -p /var/www/eagle/public
```
ارفع (بـ SFTP أو FileZilla):
| الملف | يتحط فين |
|---|---|
| `index.html` | `/var/www/eagle/public/` |
| `api.php` | `/var/www/eagle/public/` |
| `mysql/schema.sql` | `/var/www/eagle/` |
| `mysql/eagle-config.sample.php` | `/var/www/eagle/eagle-config.php` (لاحظ الاسم الجديد) |

**مهم:** ملف الإعدادات بيتحط **فوق** فولدر `public` عشان محدش يقدر يفتحه من المتصفح.

اعمل الجداول، وحط باسورد الداتابيز في ملف الإعدادات:
```bash
mysql -u root -p eagle < /var/www/eagle/schema.sql
nano /var/www/eagle/eagle-config.php      # اكتب الباسورد اللي عملته في خطوة 2
chown -R www-data:www-data /var/www/eagle
chmod 640 /var/www/eagle/eagle-config.php
```

## 4. PHP-FPM (توفير الرامات)

ارفع `mysql/php-fpm-eagle.conf` وحطه هنا (غيّر `8.3` لنسخة PHP عندك):
```bash
cp php-fpm-eagle.conf /etc/php/8.3/fpm/pool.d/eagle.conf
systemctl restart php8.3-fpm
```
وضع `ondemand` معناه إن مفيش ولا عملية PHP شغالة طول ما محدش بيستخدم السيستم، وأول ما طلب ييجي العملية بتقوم وبتقفل بعد 10 ثواني. يعني تقريباً **صفر رامات وهو مش شغال**.

## 5. nginx

```bash
cp nginx-eagle.conf /etc/nginx/sites-available/eagle
nano /etc/nginx/sites-available/eagle       # غيّر server_name للدومين أو الساب دومين بتاعك
ln -s /etc/nginx/sites-available/eagle /etc/nginx/sites-enabled/
nginx -t && systemctl reload nginx
```
لازم الدومين (أو ساب دومين زي `eagle.yourdomain.com`) يبقى عامل **A record** على IP السيرفر.

## 6. HTTPS (ضروري عشان الباسوردات)

```bash
apt install -y certbot python3-certbot-nginx
certbot --nginx -d eagle.yourdomain.com
```

## 7. أول تشغيل

افتح `https://eagle.yourdomain.com` **على طول** واعمل حساب المالك. لحد ما تعمله، أي حد يفتح اللينك يقدر يعمله هو.

## 8. (اختياري) تقليل رامات MySQL

`mysql/mysql-low-memory.cnf` بينزّل استهلاك MySQL من حوالي 400MB لحوالي 120MB.
⚠️ الإعداد ده بيأثر على MySQL كله، ومعاه داتابيز السيستم التاني. لو داتابيز السيستم التاني كبيرة، كبّر `innodb_buffer_pool_size` أو ما تستخدمش الملف ده.
```bash
cp mysql-low-memory.cnf /etc/mysql/conf.d/low-memory.cnf
systemctl restart mysql
```

## الاستهلاك المتوقع
- **PHP:** صفر وهو مش شغال، وحوالي 20MB لكل طلب وهو شغال.
- **nginx:** حوالي 5MB لو أصلاً شغال للسيستم التاني.
- **الصفحة المفتوحة:** طلب صغير جداً كل 10 ثواني (بس والصفحة قدامك، مش في الخلفية).
- **الباك أب اليومي:** بيتعمل لوحده مع أول فتح للسيستم بعد 3 الفجر، ومفيش cron.

## لو حصلت مشكلة
```bash
tail -50 /var/log/nginx/error.log
journalctl -u php8.3-fpm -n 50
```
- الصفحة بتقول "مفيش اتصال بالسيرفر": غالباً `eagle-config.php` مش في مكانه أو الباسورد غلط.
- رسالة `no_config` لما تفتح `/api.php`: ملف الإعدادات مش في `/var/www/eagle/`.
