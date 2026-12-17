<?php
// SPDX-License-Identifier: GPL-2.0-or-later

/**
 * Database plugin configuration example.
 *
 * Copy this file to `config/plugins/database.conf.php` in a deployment and
 * adjust the connection settings. The plugin is active only when the core
 * capability is also enabled in `config/pagekitchen.conf.php`:
 *
 *     'database' => ['enabled' => true],
 *
 * Secure code defaults mean "not configured": without this file the plugin
 * connects nowhere.
 */

return [
    'connection' => [
        // Supported drivers: sqlite, mysql, mariadb. MariaDB uses the MySQL
        // PDO driver; both server drivers read the `mysql` section below.
        // Any other value is refused.
        'driver' => 'sqlite',

        'sqlite' => [
            // Relative paths resolve against the application root. The file
            // must already exist and must not be inside public_html.
            // Use ':memory:' only for tests and short-lived tooling.
            'file' => 'data/pagekitchen.sqlite',
        ],

        'mysql' => [
            'host' => 'localhost',
            'port' => 3306,
            'name' => '',
            'user' => '',
            'password' => '',
            'charset' => 'utf8mb4',
            // Empty keeps the server's default collation for the charset.
            // Set this when the schema expects one, such as utf8mb4_unicode_ci.
            'collation' => '',
        ],
    ],
];
