#!/usr/bin/env php
<?php
// SPDX-License-Identifier: GPL-2.0-or-later

$root = dirname(__DIR__);
require $root . '/app/bootstrap.php';

use PageKitchen\Core\Kernel;
use PageKitchen\Services\SitemapGenerator;

$kernel = Kernel::boot($root);
$generator = new SitemapGenerator($kernel->content(), (string)$kernel->config()->get('site.base_url', ''));
file_put_contents($root . '/public_html/sitemap.xml', $generator->xml());
echo "Wrote public_html/sitemap.xml\n";
