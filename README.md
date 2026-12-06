# IPTB-LSMS (Lubricant Stock Management System for IPTB Sdn Bhd)

BCS3263 Software Quality Assurance, Semester I 2026/2027.

## What is working
* **Module 1 (Lubricant Product Management) is PHP + MySQL**: `module 1/products.php`
  Create, list with summary boxes, edit, delete with confirmation, search and filters,
  JPG/PNG image upload (2 MB limit). Validation is done on the server by one shared function
  (`includes/helpers.php`), queries use prepared statements, output is escaped, forms use a CSRF token.
  The stock quantity cannot be edited here (it changes only through deliveries, sales and adjustments).
* **Module 2 (Stock Receiving) is PHP + MySQL**: `module_2/stock-receiving.php`
  Order new stock from a supplier (purchase order, with a printable invoice), receive or cancel the order,
  add a delivery without an order, view / edit / cancel deliveries, and print stock on hand.
  Stock is changed only by the database triggers on `delivery_items`, never directly by the page.
  Rules checked on the server (`includes/helpers.php`): supplier and at least one product required, no product twice,
  whole-number quantity of 1 or more, unit cost of 0 or more, no duplicate supplier invoice number,
  dates not in the future and delivery date not before the order date. A delivery cannot be edited or cancelled
  if that would take stock below 0 (units already sold). Staff can only see and change their own location
  (checked by PHP); admin sees every location. Only the admin can place or cancel a purchase order;
  staff receive the orders for their own location. The old prototype is kept as `module_2/stock-receiving.html`.
* **Module 3 (Sales and Stock Adjustment) is PHP + MySQL**: `module_3/sales-adjustment.php`
  Record a sale (with a printable invoice), edit or delete it; record damaged or expired items and delete them;
  enter a physical stock count, which saves a count variance for every product that differs from the system balance;
  search and filter sales (product, date range) and adjustments (type); stock on hand.
  Stock is changed only by the database triggers on `sale_items` and `stock_adjustments`, never directly by the page.
  Rules checked on the server (`includes/helpers.php`): date required and not in the future, at least one product,
  no product twice, whole-number quantity of 1 or more, a sale or write-off cannot take more than is in stock
  (when a sale is edited, the units it already took count as available), a note is required for damaged/expired items,
  a count is a whole number of 0 or more and a variance needs a remark. If the stock changes while someone is counting,
  the count is refused so the variance is never worked out against an old balance. The selling price is set by the server
  (today's price for a new line; a line already on a sale keeps the price it was sold at). Count variances cannot be
  edited or deleted (enter a new count instead). Staff only see and change their own location; admin sees every location.
  An invoice can be opened from the address: `sales-adjustment.php?sale=12`.
  Security: staff are refused any record of another location and every attempt is written to the server log
  (XAMPP: `C:\xampp\apache\logs\error.log`, lines start with `IPTB-LSMS access denied`).
  Another location in the address (`?loc=`, `?sale=`) or in a form shows "Access denied"; an edit or delete
  posted with another location's sale ID answers "That sale no longer exists." and changes nothing.
  The page sends a Content-Security-Policy with a new nonce on every response (no inline styles or event handlers),
  and every PHP page sends `X-Frame-Options: DENY`, `X-Content-Type-Options: nosniff` and `Referrer-Policy`.
  Reliability: if the database connection is lost in the middle of a save, nothing is saved and the form opens
  again with what was typed and "The sale could not be saved. Try again."; if MySQL stays down, a plain page keeps
  the entries with a **Try again** button. The functions are in `module_3/functions.php`; unit tests are in `tests/`.
  The old prototype is kept as `module_3/sales-adjustment.html`.
* Module 4 is still the HTML prototype.
  The shared menu (`sidebar.js`) opens the PHP pages for Modules 1, 2 and 3. The old prototype is kept as `module 1/products.html`.

## Run it with XAMPP
1. Install XAMPP and start **Apache** and **MySQL**.
2. Copy this folder (`LSMS`) into `htdocs` (Windows: `C:\xampp\htdocs\`, macOS: `/Applications/XAMPP/xamppfiles/htdocs/`).
3. Open `http://localhost/phpmyadmin`, create a database named `iptb_lsms` (collation `utf8mb4_unicode_ci`),
   select it, then **Import** > choose `database/iptb_lsms.sql` > **Go**.
   (The file has no `CREATE DATABASE` / `USE` line, so importing without selecting the database fails with
   "No database selected".)
4. Optional: import `database/optional_patch_stock_rows.sql` the same way.
   The seed file has stock rows only for Pahang; the patch adds zero-stock rows for Kelantan.
   If you imported `iptb_lsms.sql` before 11/11/2026, also import `database/patch_sp_stock_change.sql`:
   the older export was missing the stored procedure that every stock trigger calls, so saving a delivery, sale or adjustment failed.
   For the Module 3 SQAP / SQAD test cases, `database/module3_test_data.sql` sets the starting stock of each test
   (run only the block of the test you are about to run).
5. Open `http://localhost/LSMS/login.php` and log in as `admin` / `admin123`
   (staff log in with their email, e.g. `staff.ktn@example.com`).

Database settings are in `includes/db.php` (XAMPP default: user `root`, empty password).
For anything beyond a local demo, run `database/create_app_user.sql` (after changing its password) and put that
user in `includes/db.php`: the account can only read and change rows (SELECT, INSERT, UPDATE, DELETE).

## Put it on a web host (cPanel)
1. Create a database and a database user in cPanel and give the user all privileges.
2. Select your new database in phpMyAdmin and import `database/iptb_lsms.sql` into it.
3. Upload this folder to `public_html`, then edit `includes/db.php` with the host, database, user and password.
4. Before real use: change the demo passwords, delete the `database` folder from the server after the import,
   turn off `display_errors` and use HTTPS.

## Unit tests (Module 3)
`tests/Module3Test.php` tests the Module 3 validation, stock checks and the reliability / security helpers.
It uses an in-memory SQLite database (the `pdo_sqlite` extension that comes with XAMPP), so MySQL does not need to run.
With Composer:

    composer require --dev phpunit/phpunit
    vendor/bin/phpunit

or download `phpunit.phar` (PHPUnit 9, 10 or 11) from https://phpunit.de and run `php phpunit.phar` in this folder.
`phpunit.xml.dist` loads `tests/bootstrap.php`. (The very old PHPUnit inside `C:\xampp\php` does not run on PHP 8.)

Note: the PHP pages use a PHP session login (`includes/auth.php`); access to each location is checked by PHP.
The copy of the user in sessionStorage is only used to show the name in the menu. Module 4 is still a prototype.
