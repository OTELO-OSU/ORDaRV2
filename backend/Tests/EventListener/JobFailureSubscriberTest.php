<?php

namespace App\Tests\EventListener;

use App\Entity\Dataset;
use App\Entity\User;
use App\EventListener\JobFailureSubscriber;
use App\Message\NotifiableJob;
use App\Message\RegisterDataciteMessage;
use App\Message\UpdateDataciteMessage;
use App\Repository\DatasetRepository;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\Mailer\Messenger\SendEmailMessage;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\Stamp\RedeliveryStamp;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\RawMessage;

class JobFailureSubscriberTest extends TestCase
{
    private const DOI = '10.1234/example';
    private const ADMINS = ['admin1@test.fr', 'admin2@test.fr'];
    private const AUTHOR = 'author@test.fr';

    /** @var list<Email> */
    private array $sent = [];

    /**
     * @param list<?string> $userEmails emails of the users linked to the dataset
     */
    private function subscriber(array $userEmails = [self::AUTHOR], ?\Throwable $mailerError = null): JobFailureSubscriber
    {
        $this->sent = [];

        $mailer = $this->createStub(TransportInterface::class);
        $mailer->method('send')->willReturnCallback(function (RawMessage $message) use ($mailerError) {
            if ($mailerError) {
                throw $mailerError;
            }
            $this->sent[] = $message;

            return null;
        });

        $dataset = (new Dataset())->setDoi(self::DOI);
        foreach ($userEmails as $email) {
            $user = $this->createStub(User::class);
            $user->method('getEmail')->willReturn($email);
            $dataset->addUser($user);
        }
        $repo = $this->createStub(DatasetRepository::class);
        $repo->method('findOneBy')->willReturn($dataset);

        return new JobFailureSubscriber(
            $mailer,
            $repo,
            $this->createStub(LoggerInterface::class),
            ['no-reply@test.fr'],
            // ADMIN_EMAIL may hold several addresses
            ' '.implode(' , ', self::ADMINS).' ',
        );
    }

    private function event(object $message, int $retries, bool $willRetry): WorkerMessageFailedEvent
    {
        $envelope = new Envelope($message, $retries > 0 ? [new RedeliveryStamp($retries)] : []);
        $error = new HandlerFailedException($envelope, [new \RuntimeException('DataCite down')]);
        $event = new WorkerMessageFailedEvent($envelope, 'async_datacite', $error);
        if ($willRetry) {
            $event->setForRetry();
        }

        return $event;
    }

    /** @return list<string> */
    private function recipients(): array
    {
        return array_map(static fn (Email $e) => $e->getTo()[0]->getAddress(), $this->sent);
    }

    public function testFirstFailureNotifiesAdminsAndAuthor(): void
    {
        $this->subscriber()->onFailure($this->event(new RegisterDataciteMessage(self::DOI), 0, true));

        self::assertEqualsCanonicalizing([...self::ADMINS, self::AUTHOR], $this->recipients());
        self::assertStringContainsString('Job failed, retrying', $this->sent[0]->getSubject());
        self::assertStringContainsString(self::DOI, $this->sent[0]->getSubject());
        self::assertSame('no-reply@test.fr', $this->sent[0]->getFrom()[0]->getAddress());
    }

    public function testAdminsSeeTheErrorButTheAuthorDoesNot(): void
    {
        $this->subscriber()->onFailure($this->event(new RegisterDataciteMessage(self::DOI), 0, true));

        foreach ($this->sent as $email) {
            if ($email->getTo()[0]->getAddress() === self::AUTHOR) {
                self::assertStringNotContainsString('DataCite down', $email->getTextBody());
            } else {
                self::assertStringContainsString('DataCite down', $email->getTextBody());
            }
        }
    }

    public function testIntermediateRetriesAreSilent(): void
    {
        $this->subscriber()->onFailure($this->event(new RegisterDataciteMessage(self::DOI), 5, true));

        self::assertSame([], $this->sent);
    }

    public function testGivingUpNotifiesAdminsAndAuthorAgain(): void
    {
        $this->subscriber()->onFailure($this->event(new RegisterDataciteMessage(self::DOI), 24, false));

        self::assertEqualsCanonicalizing([...self::ADMINS, self::AUTHOR], $this->recipients());
        self::assertStringContainsString('Job abandoned', $this->sent[0]->getSubject());
    }

    public function testJobCanOptOutOfAuthorNotification(): void
    {
        $quiet = new class(self::DOI) implements NotifiableJob {
            public function __construct(private string $doi) {}

            public function getDatasetDoi(): string { return $this->doi; }

            public function shouldNotifyAuthor(): bool { return false; }
        };

        $this->subscriber()->onFailure($this->event($quiet, 0, true));

        self::assertEqualsCanonicalizing(self::ADMINS, $this->recipients());
    }

    public function testJobWithoutDatasetOnlyNotifiesAdmins(): void
    {
        // e.g. a message that does not implement NotifiableJob
        $this->subscriber()->onFailure($this->event(new \stdClass(), 0, true));

        self::assertEqualsCanonicalizing(self::ADMINS, $this->recipients());
        self::assertStringNotContainsString(' - ', $this->sent[0]->getSubject());
    }

    public function testDatasetWithoutLinkedUsersOnlyNotifiesAdmins(): void
    {
        $this->subscriber([])->onFailure($this->event(new RegisterDataciteMessage(self::DOI), 0, true));

        self::assertEqualsCanonicalizing(self::ADMINS, $this->recipients());
    }

    public function testUsersWithoutEmailAreIgnored(): void
    {
        $this->subscriber([null, self::AUTHOR, self::AUTHOR])->onFailure($this->event(new RegisterDataciteMessage(self::DOI), 0, true));

        // one mail to the author, even though linked twice and another user has no email
        self::assertEqualsCanonicalizing([...self::ADMINS, self::AUTHOR], $this->recipients());
    }

    public function testFailingEmailJobDoesNotTriggerMoreEmails(): void
    {
        $this->subscriber()->onFailure($this->event(new SendEmailMessage(new Email()), 0, true));

        self::assertSame([], $this->sent);
    }

    public function testMailerFailureNeverBreaksTheWorker(): void
    {
        $subscriber = $this->subscriber([self::AUTHOR], new \RuntimeException('smtp down'));

        $subscriber->onFailure($this->event(new RegisterDataciteMessage(self::DOI), 0, true));

        self::assertSame([], $this->sent); // reaching this line means nothing was thrown
    }

    public function testDataciteMessagesDeclareNotifiableJob(): void
    {
        // The subscriber relies on instanceof: having the methods without "implements" silently skips the author.
        $register = new RegisterDataciteMessage(self::DOI);
        $update = new UpdateDataciteMessage(self::DOI, 1);

        self::assertInstanceOf(NotifiableJob::class, $register);
        self::assertInstanceOf(NotifiableJob::class, $update);
        self::assertSame(self::DOI, $register->getDatasetDoi());
        self::assertSame(self::DOI, $update->getDatasetDoi());
    }
}