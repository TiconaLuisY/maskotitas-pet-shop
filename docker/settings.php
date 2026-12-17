<?php

$databases['default']['default'] = [
  'database' => getenv('DRUPAL_DB_NAME') ?: 'patitas',
  'username' => getenv('DRUPAL_DB_USER') ?: 'patitas',
  'password' => getenv('DRUPAL_DB_PASSWORD') ?: '',
  'host' => getenv('DRUPAL_DB_HOST') ?: 'db',
  'port' => '3306',
  'driver' => 'mysql',
  'namespace' => 'Drupal\\mysql\\Driver\\Database\\mysql',
  'autoload' => 'core/modules/mysql/src/Driver/Database/mysql/',
  'prefix' => '',
];
$settings['hash_salt'] = getenv('DRUPAL_HASH_SALT') ?: '';
$settings['trusted_host_patterns'] = ['^(localhost|127\.0\.0\.1)$'];
if ($elastic_ip = getenv('PATITAS_ELASTIC_IP')) {
  $settings['trusted_host_patterns'][] = '^' . preg_quote($elastic_ip, '/') . '$';
}
$settings['file_private_path'] = getenv('DRUPAL_PRIVATE_PATH') ?: dirname(DRUPAL_ROOT) . '/private';
$settings['config_sync_directory'] = dirname(DRUPAL_ROOT) . '/config/sync';
$settings['update_free_access'] = FALSE;
$settings['rebuild_access'] = FALSE;
$settings['file_scan_ignore_directories'] = ['node_modules', 'bower_components'];
$config['system.logging']['error_level'] = 'hide';
// Email is intentionally collected locally rather than sent to real recipients.
$config['system.mail']['interface']['default'] = 'test_mail_collector';
