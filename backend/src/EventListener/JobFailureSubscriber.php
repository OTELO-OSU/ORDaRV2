<?php

namespace App\EventListener;

use App\Message\NotifiableJob;
use App\Repository\DatasetRepository;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Mailer\Messenger\SendEmailMessage;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\Stamp\RedeliveryStamp;
use Symfony\Component\Mime\Email;

final class JobFailureSubscriber implements EventSubscriberInterface
{
    public function __construct(
        // TransportInterface sends immediately, even if MailerInterface is routed to Messenger
        private TransportInterface $mailer,
        private DatasetRepository $datasetRepository,
        private LoggerInterface $logger,
        #[Autowire('%noreply%')] private array $noreply,
        #[Autowire('%admin_email%')] private string $adminEmail,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        // Priority below 100: Symfony has already decided whether to retry
        return [WorkerMessageFailedEvent::class => ['onFailure', 0]];
    }

    public function onFailure(WorkerMessageFailedEvent $event): void
    {
        $envelope = $event->getEnvelope();
        $message = $envelope->getMessage();

        // A failing email must not generate more emails
        if ($message instanceof SendEmailMessage) {
            return;
        }

        $retries = RedeliveryStamp::getRetryCountFromEnvelope($envelope);

        // Email on the first failure and when giving up, not on every retry
        if ($event->willRetry() && $retries > 0) {
            return;
        }

        $error = $event->getThrowable()->getPrevious() ?? $event->getThrowable();
        $job = (new \ReflectionClass($message))->getShortName();
        $doi = $message instanceof NotifiableJob ? $message->getDatasetDoi() : null;
        $subject = sprintf(
            '[%s] %s%s',
            $event->willRetry() ? 'Job failed, retrying' : 'Job abandoned',
            $job,
            $doi ? ' - '.$doi : ''
        );
        $status = $event->willRetry()
            ? 'It will be retried automatically for about 24 hours.'
            : sprintf('It was abandoned after %d retries. An administrator has to act.', $retries);

        // ADMIN_EMAIL can hold one address or several separated by commas
        foreach (array_filter(array_map('trim', explode(',', $this->adminEmail))) as $admin) {
            $this->send($admin, $subject, $status."\n\nError: ".$error->getMessage());
        }

        if (!$message instanceof NotifiableJob || !$message->shouldNotifyAuthor()) {
            $this->logger->warning('Author not notified: '.$message::class.' does not implement NotifiableJob or shouldNotifyAuthor() is false');

            return;
        }

        try {
            $dataset = $this->datasetRepository->findOneBy(['DOI' => $doi]);
            $authorsEmails = $dataset
                ? array_values(array_unique(array_filter(
                    array_map(fn ($user) => $user->getEmail(), $dataset->getUsers()->toArray())
                )))
                : [];
        } catch (\Throwable $e) {
            $this->logger->error('Could not find the authors of '.$doi, ['exception' => $e]);

            return;
        }

        if ($authorsEmails) {
            // No technical details for the author
            foreach ($authorsEmails as $authorEmail) {
                $this->send($authorEmail, $subject, 'A processing step for your dataset '.$doi." failed.\n".$status);
            }
        } else {
            $this->logger->warning('Author not notified: no email found for '.$doi);
        }
    }

    private function send(string $to, string $subject, string $body): void
    {
        try {
            $this->mailer->send((new Email())->from($this->noreply[0])->to($to)->subject($subject)->text($body));
        } catch (\Throwable $e) {
            // Never let a mail problem break the worker
            $this->logger->error('Could not send job failure email to '.$to, ['exception' => $e]);
        }
    }
}