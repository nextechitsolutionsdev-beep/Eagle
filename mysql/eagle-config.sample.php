<?php
// Copy this file to  eagle-config.php  ONE FOLDER ABOVE the site folder
// (e.g. site in /var/www/eagle/public → config in /var/www/eagle/eagle-config.php)
// so the database password is never reachable from the browser.
return [
  'db_host' => '127.0.0.1',
  'db_port' => 3306,
  'db_name' => 'eagle',
  'db_user' => 'eagle',
  'db_pass' => 'CHANGE-ME',
];
