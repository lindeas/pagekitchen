#!/usr/bin/env php
<?php
// SPDX-License-Identifier: GPL-2.0-or-later

/**
 * Optional offline sitemap writer.
 *
 * The application already serves a dynamic sitemap. This script exists for
 * deployments that explicitly want a static artifact and understand that it
 * must be regenerated when content or configuration changes.
 */

$root = dirname(__DIR__);
require $root . '/app/bootstrap.php';

use PageKitchen\Core\Kernel;
use PageKitchen\Services\SitemapGenerator;

$kernel = Kernel::boot($root);
$generator = new SitemapGenerator(
    $kernel->content(),
    fn(string $path = ''): string => $kernel->absoluteUrlFor($path)
);
file_put_contents($root . '/public_html/sitemap.xml', $generator->xml());
echo "Wrote public_html/sitemap.xml\n";
