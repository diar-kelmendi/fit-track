# FitTrack

FitTrack is a fitness web app: an exercise library with muscle diagrams, goal tracking, a BMI calculator, a weight log with charts and an AI trainer chat.

It is a **school project**. Payments are demo payments only: no real money is charged and no card data is stored.
Official site: <https://diarkelmendi.shkolladigjitaleprizren.com/>

## Features

- **Exercise library**: 162 exercises in 13 groups (chest, back, shoulders, biceps, triceps, forearms, core, quads, hamstrings, glutes, calves, cardio, full body), with search, filters by group and difficulty, sets/reps/rest, a photo and a muscle diagram for each exercise.
- **Accounts**: sign up (minimum age 16, checked on the server), log in, password reset by email (the link works once and expires after 15 minutes). Changing or resetting the password logs out all other sessions.
- **Plans**: Free, Starter, Pro and Elite, with monthly or yearly billing (demo payments). The plan decides which exercises, difficulty levels and features are unlocked.
- **Goals**: create, edit and delete goals, with templates and filters (Starter and up).
- **BMI calculator**: metric and imperial units, with a result table and a health notice (Starter and up).
- **Progress**: weight log with charts and history, on every account including Free.
- **AI trainer**: chat with an AI model through NVIDIA NIM. It asks for consent before the first message. Starter: 15 messages a month, Pro: 50, Elite: unlimited. On Pro the AI suggests goals that you can save; on Elite it can also create workout plans, set goals and save exercises for you.
- **Admin panel**: statistics (new users, plan distribution, demo revenue), user management (change plan, ban, unban, delete), and custom exercises with uploaded images.
- **Privacy**: export all your data as a file, delete your account, withdraw AI consent, delete stored body data. Only one cookie (the login session); preferences are stored in the browser only.
- **Contact form**: messages are sent by email to the site owner.
- **Light and dark mode**, keyboard support and screen reader support (aimed at WCAG 2.2 AA).
- **Legal pages**: Privacy, Terms, Cookies and Credits.

## Tech stack

- HTML, CSS, JavaScript
- [Bootstrap 5](https://getbootstrap.com/) and Bootstrap Icons
- [Chart.js](https://www.chartjs.org/)
- PHP
- MySQL
- [PHPMailer](https://github.com/PHPMailer/PHPMailer) (email through Gmail SMTP)
- [NVIDIA NIM](https://build.nvidia.com/) (AI trainer chat)

All libraries and fonts are stored in the project (`vendor/`), so the site does not load anything from other servers.

## Requirements

- [Laragon](https://laragon.org/) or [XAMPP](https://www.apachefriends.org/) (Apache + PHP + MySQL)
- PHP 8.x (tested with PHP 8.3) with the `pdo_mysql`, `openssl` and `curl` extensions
- MySQL 8 (tested with MySQL 8.4). MariaDB 10.5 or newer should work, but has not been tested.
- For email (password reset, contact form): a Gmail account with an [app password](https://myaccount.google.com/apppasswords)
- For the AI trainer: a free NVIDIA API key from <https://build.nvidia.com/>

## Install and run

1. **Copy the project folder** into the web folder:
   - Laragon: `C:\laragon\www\`
   - XAMPP: `C:\xampp\htdocs\`

   Or clone it there:

   ```bash
   git clone https://github.com/diar-kelmendi/fittrack.git
   ```

2. **Create the config file.** Copy `backend/config.example.php` to `backend/config.php` and fill in:
   - `DB_USER` and `DB_PASS`: your MySQL user and password (Laragon and XAMPP: `root` with an empty password)
   - `SMTP_USER` and `SMTP_PASS`: your Gmail address and Gmail app password
   - `NVIDIA_API_KEY`: your NVIDIA API key
   - `ADMIN_PASSWORD`: the password for the admin account, used on its first login
   - `OWNER_EMAIL`: where contact form messages are sent

3. **Start Apache and MySQL** (Laragon: "Start All"; XAMPP: start Apache and MySQL in the control panel).

4. **Create the database**, in one of two ways:
   - open `http://localhost/<folder>/backend/setup.php` in the browser, or
   - import `backend/database.sql` with phpMyAdmin, HeidiSQL or the MySQL command line:

     ```bash
     mysql -u root -p < backend/database.sql
     ```

   This creates the database `praktik_diar` with all tables and the demo data.

5. **Open the site:** `http://localhost/<folder>/`, for example `http://localhost/fittrack/`.

## Updating an existing database

After getting new changes (for example with `git pull`), run the database file again: open `backend/setup.php` in the browser or import `backend/database.sql` again.

This is safe to repeat. It only creates tables and columns that are missing and uses `INSERT IGNORE` for the demo rows, so existing accounts and data are kept.

## Demo accounts

`backend/database.sql` creates an admin account and ten demo users with different plans, so every feature can be tried. Their login emails are in that file. Passwords are not listed here.

The demo emails are made-up addresses. The site never sends email to them or to the admin login address.

## Folder structure

```
fittrack/
├── index.html               redirects to pages/index.html
├── pages/                   all pages (home, exercises, goals, BMI, progress, AI trainer, pricing, admin, legal pages, ...)
├── scripts/                 JavaScript (shared helpers, exercise data, admin panel, cookie notice)
├── style/style.css          all styles, light and dark mode
├── images/                  photos, muscle diagrams and other images
├── vendor/                  Bootstrap, Bootstrap Icons, Chart.js and fonts (self-hosted)
├── backend/
│   ├── config.example.php   example config (copy to config.php)
│   ├── database.sql         database tables and demo data
│   ├── setup.php            runs database.sql from the browser
│   ├── mailer.php           sends email with PHPMailer
│   ├── subscription.php     plans, prices and AI message limits
│   ├── muscle_map.php       builds the muscle diagrams
│   ├── muscle_map/          muscle diagram layers
│   ├── tools/               scripts that generate the muscle images
│   └── api/                 JSON API: auth, admin, AI, goals, progress, exercises, subscribe, contact
│       └── phpmailer/       PHPMailer
└── uploads/                 images uploaded in the admin panel (not in git)
```

## Credits and legal

- [Credits](pages/credits.html): libraries, fonts, photos (Unsplash) and their licences
- [Privacy Policy](pages/privacy.html)
- [Terms of Use](pages/terms.html)

## Screenshots

_Screenshots will be added here._

<!--
![Home page](docs/screenshots/home.png)
![Exercise library](docs/screenshots/exercises.png)
![Progress page](docs/screenshots/progress.png)
-->

## Author

**Diar Kelmendi**: [github.com/diar-kelmendi](https://github.com/diar-kelmendi)
