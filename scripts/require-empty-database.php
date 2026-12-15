<?php
// An existing database must never be reinstalled automatically.
$dsn = 'mysql:host=' . (getenv('DRUPAL_DB_HOST') ?: 'db') . ';dbname=' . (getenv('DRUPAL_DB_NAME') ?: 'patitas');
$db = new PDO($dsn, getenv('DRUPAL_DB_USER') ?: 'patitas', getenv('DRUPAL_DB_PASSWORD') ?: '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
if ($db->query('SHOW TABLES')->fetch()) {
  fwrite(STDERR, "La base de datos ya contiene tablas. Se cancela la instalación para conservar los datos.\n");
  exit(1);
}
