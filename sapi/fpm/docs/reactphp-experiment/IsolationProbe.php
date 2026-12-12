<?php
namespace App\Controller;

use App\Entity\ProbeNote;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Doctrine\DBAL\Connection;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\User\InMemoryUser;

/** Several things a request reads from shared services after it has waited. Prints which ones were its own. */
class IsolationProbe extends AbstractController
{
    #[Route('/probe', name: 'probe')]
    public function __invoke(RequestStack $stack, UrlGeneratorInterface $urls, EntityManagerInterface $em, Connection $db, TokenStorageInterface $tokens): Response
    {
        $id = (int) $stack->getCurrentRequest()->query->get('id');

        $tokens->setToken(new UsernamePasswordToken(new InMemoryUser("user$id", null), 'main'));
        $note = new ProbeNote($id);
        $em->persist($note);

        $db->fetchOne('SELECT pg_sleep(0.02)');   // the request waits here, others run

        $stackOk = (int) $stack->getCurrentRequest()?->query->get('id') === $id;
        $host = parse_url($urls->generate('probe', [], UrlGeneratorInterface::ABSOLUTE_URL), PHP_URL_HOST);
        $routerOk = $host === "h$id.test";
        $pending = array_values(array_map(fn (ProbeNote $n) => $n->owner, $em->getUnitOfWork()->getScheduledEntityInsertions()));
        $emOk = $pending === [$id];
        $userOk = $tokens->getToken()?->getUserIdentifier() === "user$id";

        return new Response(sprintf('id=%d stack=%d router=%d em=%d user=%d tok=%s pending=%s', $id, $stackOk, $routerOk, $emOk, $userOk, $tokens->getToken()?->getUserIdentifier() ?? 'none', json_encode($pending)));
    }
}
