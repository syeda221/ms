# Google Drive Cloud Backup & Offline Restore — Setup Guide

Is guide mein **Google Cloud Setup (sirf 1 baar)**, **Live Server**, aur **Local Windows PC (XAMPP/Laragon)** par Cloud Backup & Restore chalane ke mukammal aur aasaan steps hain.

---

## 1. Google Cloud Console Setup (Sirf EK Baar — Developer/Vendor ke Liye)

Yeh setup sirf **1 dafa** aapke software ke liye hota hai. Har client ke liye alag project banane ki zaroorat nahi.

1. [Google Cloud Console](https://console.cloud.google.com/) par apni Gmail se login karein aur **New Project** banayein (e.g. `MS Retail ERP`).
2. **APIs & Services → Library** mein ja kar **`Google Drive API`** search karein aur **Enable** karein.
3. **Google Auth Platform → Overview → Get started**:
   - **App Information:** App name (`MS Retail ERP`) aur apna email daal kar **Next** karein.
   - **Audience:** **`External`** select karke **Next** karein.
   - **Contact Information:** Apna email daal kar **Create** dabayein.
4. **Google Auth Platform → Clients → + Create client**:
   - Application type: **`Web application`**
   - **Authorized redirect URIs** mein yeh sab URLs add karein:
     - Local (`php artisan serve`): `http://127.0.0.1:8000/settings/google-drive/callback`
     - Local (XAMPP/Laragon): `http://localhost/settings/google-drive/callback`
     - Live Domain: `https://yourdomain.com/settings/google-drive/callback`
   - **Create** dabayein aur **Client ID** + **Client Secret** copy kar lein.
5. **Testing vs Live Users:**
   - **Testing ke dauran:** **Google Auth Platform → Audience → Test users** mein testing emails add karein.
   - **Live launch ke baad:** **Audience → Publish App** kar dein taake koi bhi client apni Gmail khud connect kar sake.

---

## 2. Live Server Setup Steps

Live server par SSH terminal mein project folder ke andar yeh steps chalayein:

1. **Code & Packages Update Karein:**
   ```bash
   git pull origin main
   composer install --no-dev --optimize-autoloader
   ```

2. **`.env` File Mein Google Credentials Add Karein:**
   ```env
   GOOGLE_CLIENT_ID=your_client_id_here
   GOOGLE_CLIENT_SECRET=your_client_secret_here
   GOOGLE_REDIRECT_URI=https://yourdomain.com/settings/google-drive/callback
   ```

3. **Database Migration & Cache Clear:**
   ```bash
   php artisan migrate --force
   php artisan config:clear
   php artisan view:clear
   ```

4. **Auto-Backup Cron Job Lagayein (cPanel / Linux Crontab):**
   cPanel → **Cron Jobs** mein har minute ke liye yeh command add karein:
   ```bash
   * * * * * cd /path/to/your/project && php artisan schedule:run >> /dev/null 2>&1
   ```
   - Is se rozana **11:30 PM** ko auto backup Drive par upload hoga (`backup:run --drive`), aur har **15 minute** mein pending backups sync honge (`backup:sync-pending`).

---

## 3. Local Windows PC (Offline / XAMPP / Laragon) Setup Steps

Agar kisi client ko offline PC par software install karke dena ho:

1. **Project & Database:**
   - Project folder PC par copy karein aur `composer install` chalayein.
   - MySQL mein naya database banayein (e.g. `erp_local`).
   - `.env` mein apna local DB aur wahi **Google Client ID & Secret** daalein:
     ```env
     DB_DATABASE=erp_local
     DB_USERNAME=root
     DB_PASSWORD=

     GOOGLE_CLIENT_ID=your_client_id_here
     GOOGLE_CLIENT_SECRET=your_client_secret_here
     GOOGLE_REDIRECT_URI=http://127.0.0.1:8000/settings/google-drive/callback
     ```

2. **Migration & Clear Cache:**
   ```bash
   php artisan migrate
   php artisan config:clear
   php artisan view:clear
   ```

3. **Windows Task Scheduler (Local Auto-Backup ke Liye — Optional):**
   - **Task Scheduler → Create Basic Task** → Trigger: **Daily** (repeat every `5 minutes` or `1 hour`).
   - Action: **Start a program** → Program: `C:\xampp\php\php.exe` → Arguments: `D:\path\to\project\artisan schedule:run`

---

## 4. Software Use Karne ka Tarika (Connect, Backup & 1-Click Restore)

1. Browser mein **`/settings/cloud-backup`** kholein (ya **Website Control → Google Drive Backup**).
2. **Connect Google Drive:**
   - Apni Gmail select karein → *(Testing mode mein)* **Advanced → Go to App** → **Drive permission checkbox TICK zaroor karein** → **Allow**.
3. **Backup Now:**
   - Instant backup ban kar aapki Google Drive ke **`ERP Backups/`** folder mein save ho jayega.
   - Agar internet band ho to local `storage/app/backups/local/` mein save rehta hai, aur internet aate hi **Sync Pending** (ya auto cron) se upload ho jata hai.
4. **Naye PC par Data Wapis Laana (1-Click Restore):**
   - Naye/offline PC par software install karke wohi **Gmail** connect karein.
   - **"Backups Stored on Google Drive"** table mein apni backup file ke saamne **Restore** dabayein.
   - Software pehle current DB ka safety snapshot banata hai, phir poora data (`Sales`, `Customers`, `Ledgers`, `Vouchers`, `Stock`) restore kar deta hai.

---

## 5. Common Errors & Quick Fixes

| Error | Wajah & Hal |
| :--- | :--- |
| `GOOGLE_CLIENT_ID not configured` | `.env` mein `GOOGLE_CLIENT_ID` & `SECRET` add karke `php artisan config:clear` chalayein. |
| `Error 403: access_denied` | Testing mode mein yeh Gmail **Test users** list mein nahi hai — Audience mein add karein. |
| `insufficientPermissions` (403) | Google consent screen par Drive wala checkbox tick nahi hua — **Disconnect** karke checkbox tick karke dubara connect karein. |
| `Token refresh failed: Bad Request` | Purana token expire/revoke hua hai — top notice par **Reconnect** button dabayein. |
| `GET method not supported` | `/settings/cloud-backup/restore-drive` ko browser mein refresh na karein; `/settings/cloud-backup` khol kar button dabayein. |
