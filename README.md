# BRACU-CSE-370-PROJECT
A collaborative website development project for a BRAC UNIVERSITY course, developed by a team of three members.

## Local Setup (XAMPP)

1. Place this repository inside your XAMPP `htdocs` folder (e.g. `C:\xampp\htdocs\BRACU-CSE-370-PROJECT\`).
2. Start **Apache** and **MySQL** from the XAMPP Control Panel.
3. Open **phpMyAdmin** (`http://localhost/phpmyadmin`) and import `database/schema.sql`, then `database/seed.sql` (database: `bracu_sics`).
4. Ensure `config/db.php` exists locally (ignored by Git via `.gitignore`) and connects to `bracu_sics` (`host=localhost`, `user=root`, `password=''`, `charset=utf8mb4`).
5. Open `http://localhost/BRACU-CSE-370-PROJECT/` in your browser.

## Seeded Test Accounts (`database/seed.sql`)

Password for all seeded accounts: `password123`

| Role | Identifier(s) | Password |
| :--- | :--- | :--- |
| Student 1 | `student1@example.com` or `00000001` | `password123` |
| Student 2 | `student2@example.com` or `00000002` | `password123` |
| SIC Staff | `staff1@example.com` or `STAFF001` | `password123` |
| Admin | `admin` | `password123` |

## Authentication & Session Keys

- `login.php` authenticates students/staff against `` `USER` `` (`email` or `bracu_id`) and admins against `` `ADMIN` `` (`username`) using PDO prepared statements and `password_verify()`.
- `register.php` registers new `STUDENT` or `SIC_STAFF` accounts using `password_hash(..., PASSWORD_DEFAULT)` and explicit `INSERT` column lists inside a transaction.
- On successful login, `login.php` regenerates the session ID and sets:
  - `$_SESSION['user_id']`
  - `$_SESSION['bracu_id']`
  - `$_SESSION['name']`
  - `$_SESSION['role']` (`"STUDENT"` or `"SIC_STAFF"`)
  - `$_SESSION['is_admin']`
  - `$_SESSION['admin_id']`
  and redirects to `index.php`.
- `includes/auth_check.php` provides `require_login(array $roles = [])` for protected pages.
- `config/db.php` and `dev_login.php` are listed in `.gitignore` so local credentials and dev helpers are never tracked by Git.
