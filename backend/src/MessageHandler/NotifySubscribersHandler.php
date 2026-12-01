<?php
namespace App\MessageHandler;

use App\Message\NotifySubscribersMessage;
use App\Repository\DatasetRepository;
use App\Entity\User;
use App\Entity\Category;
use App\Service\MailService;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Doctrine\ORM\EntityManagerInterface;
use App\Entity\Dataset;

#[AsMessageHandler]
class NotifySubscribersHandler
{
    private DatasetRepository $datasetRepository;
    private LoggerInterface $logger;
    private MailService $mailService;
    private EntityManagerInterface $em;

    public function __construct(DatasetRepository $datasetRepository, LoggerInterface $logger, EntityManagerInterface $em, MailService $mailService)
    {
        $this->datasetRepository = $datasetRepository;
        $this->logger = $logger;
        $this->em = $em;
        $this->mailService = $mailService;
    }

    public function __invoke(NotifySubscribersMessage $message): void
    { 
        $dataset = $this->datasetRepository->findOneBy(['DOI'=> $message->getDatasetId()]);
        if (!$dataset) {
            $this->logger->error('Dataset not found');
            return;
        }
        if ($message->shouldSkipMinor()) {
            $this->updateSyncState($dataset, 'notify', 'done');
            return;
        }
        try{
            $notifyOpen = $dataset->getMetadata()['accessType'] === 'Open' ?? false;

            // Collect target author ids (from associated User entities on the dataset)
            $targetAuthorIds = [];
            foreach ($dataset->getUsers()->toArray() as $authorUser) {
                if ($authorUser instanceof User && $authorUser->getId()) {
                    $targetAuthorIds[] = (string) $authorUser->getId();
                }
            }

            // Collect target domain/category ids
            $targetDomainIds = [];
            foreach ($dataset->getCategories()->toArray() as $cat) {
                if (method_exists($cat, 'getId') && $cat->getId()) {
                    $targetDomainIds[] = (string) $cat->getId();
                }
            }

            // Query users who subscribed to any of the target authors or categories
            $emailsToNotify = [];

            if (!empty($targetAuthorIds) || !empty($targetDomainIds)) {
                $qb = $this->em->createQueryBuilder();
                $qb->select('u')
                    ->from(User::class, 'u')
                    ->leftJoin('u.subscribedUsers', 'su')
                    ->leftJoin('u.subscribedCategories', 'sc');

                $orX = $qb->expr()->orX();
                if (!empty($targetAuthorIds)) {
                    $orX->add($qb->expr()->in('su.id', ':authorIds'));
                    $qb->setParameter('authorIds', $targetAuthorIds);
                }
                if (!empty($targetDomainIds)) {
                    $orX->add($qb->expr()->in('sc.id', ':domainIds'));
                    $qb->setParameter('domainIds', $targetDomainIds);
                }

                $qb->where($orX);

                $subscribedUsers = $qb->getQuery()->getResult();

                foreach ($subscribedUsers as $user) {
                    // Skip user already in the subscription list
                    if (in_array($user->getEmail(), array_column($emailsToNotify, 'email'), true)) continue;
                    // Skip users without an email
                    if (!$user || !$user->getEmail()) continue;
                    // Don't notify the dataset authors themselves
                    if (in_array((string)$user->getId(), $targetAuthorIds, true)) continue;

                    // Determine which subscription type triggered the notification
                    $filteredAuthors = array_filter(
                        $user->getSubscribedUsers()->toArray(),
                        fn(User $u) => in_array((string) $u->getId(), $targetAuthorIds, true)
                    );
                    $filteredAuthors = array_map(
                        fn(User $u) => trim($u->getFirstname() . ' ' . $u->getName()),
                        $filteredAuthors
                    );

                    $filteredCategories = array_filter(
                        $user->getSubscribedCategories()->toArray(),
                        fn(Category $c) => in_array((string) $c->getId(), $targetDomainIds, true)
                    );
                    $filteredCategories = array_map(
                        fn(Category $c) => $c->getName(),
                        $filteredCategories
                    );
                    $emailsToNotify[] = ['email' => $user->getEmail(), 'authors' => array_values($filteredAuthors), 'categories' => array_values($filteredCategories)];
                }
            }
            if (!empty($emailsToNotify)) {
                $this->mailService->sendDatasetSubscriptionNotification($dataset, $emailsToNotify, $notifyOpen);
            }
            $this->updateSyncState($dataset, 'notify', 'done');
        } catch (\Throwable $e) {
            $this->logger->error('Error notifying subscribers: ' . $e->getMessage());
            $this->updateSyncState($dataset, 'notify', 'failed', $e->getMessage());
        }
    }

    private function updateSyncState(Dataset $dataset, string $key, string $status, ?string $errorMessage = null): void
    {
        $syncState = $dataset->getSyncState();
        $syncState[$key] = [
            'status' => $status,
            'updatedAt' => (new \DateTime())->format('c'),
            'error' => $errorMessage,
        ];
        $dataset->setSyncState($syncState);
        $this->datasetRepository->save($dataset, true);
    }
}