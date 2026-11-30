<?php

declare(strict_types=1);

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Kernel;

require __DIR__.'/bootstrap.php';

$kernel = new Kernel($_SERVER['APP_ENV'], (bool) $_SERVER['APP_DEBUG']);
$kernel->boot();

$doctrine = $kernel->getContainer()->get('doctrine');
assert($doctrine instanceof Doctrine\Persistence\ManagerRegistry);
$objectManager = $doctrine->getManager();
assert($objectManager instanceof EntityManagerInterface);

return $objectManager;
