<?php
namespace App\Controller;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/** Reads the current request from shared services after a wait: shows whether overlapping requests see each other. */
class WhoAmIController extends AbstractController
{
    private static array $idle = [];

    #[Route('/whoami', name: 'whoami')]
    public function __invoke(RequestStack $stack): Response
    {
        $mine = $stack->getCurrentRequest()->query->get('id');
        $db = array_pop(self::$idle) ?? DriverManager::getConnection(['driver' => 'pdo_pgsql', 'host' => 'fpma-pg', 'user' => 'postgres', 'dbname' => 'postgres']);
        $db->fetchAssociative('SELECT pg_sleep(0.02)');
        self::$idle[] = $db;
        $seen = $stack->getCurrentRequest()?->query->get('id');
        $master = $stack->getMainRequest()?->query->get('id');
        $fromService = $this->container->get('request_stack')->getCurrentRequest()?->query->get('id');

        return new Response("mine=$mine current=$seen main=$master");
    }
}
