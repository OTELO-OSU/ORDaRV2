<?php
namespace App\Tests\Stub;

class NoopElasticaListener implements \Doctrine\Common\EventSubscriber
{
    public function getSubscribedEvents(): array { return []; }
}