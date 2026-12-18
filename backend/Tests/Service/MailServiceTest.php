<?php

namespace App\Tests\Service;

use App\Service\MailService;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Email;

class MailServiceTest extends TestCase
{
    private function service(MailerInterface $mailer): MailService
    {
        return new MailService(
            $this->createStub(EntityManagerInterface::class),
            $mailer,
            new ParameterBag([
                'kernel.project_dir' => sys_get_temp_dir(),
                'frontend_link' => 'https://example.test',
                'noreply' => ['noreply@example.test'],
                'admin_email' => 'admin@example.test',
            ]),
        );
    }

    public function testSendMessageNotificationEscapesSenderInHtmlAndEncodesMailto(): void
    {
        $mailer = $this->createMock(MailerInterface::class);
        $mailer->expects(self::atLeastOnce())->method('send')->with(self::callback(
            static function (Email $email): bool {
                $html = $email->getHtmlBody();
                return str_contains($html, '&lt;sender@example.test&gt;')
                    && !str_contains($html, '<sender@example.test>')
                    && str_contains($html, 'mailto:%3Csender%40example.test%3E');
            }
        ));

        $this->service($mailer)->sendMessageNotification(
            '<sender@example.test>',
            'ADMIN',
            '<message>',
            'Subject',
        );
    }

    public function testSendResponseMessageRequestSendsEmailWithEscapedContent(): void
    {
        $mailer = $this->createMock(MailerInterface::class);
        $mailer->expects(self::once())->method('send')->with(self::isInstanceOf(Email::class));

        $this->service($mailer)->sendResponseMessageRequest(
            'Sender',
            'recipient@example.test',
            '<message>',
            'Subject',
            '10.1234/example',
        );
    }

    public function testSendRorSyncReportSendsEmail(): void
    {
        $mailer = $this->createMock(MailerInterface::class);
        $mailer->expects(self::once())->method('send')->with(self::isInstanceOf(Email::class));

        $_ENV['ADMIN_EMAIL'] = 'admin@example.test';
        $this->service($mailer)->sendRORSyncReport([
            'processed' => 1,
            'updated' => 1,
            'unchanged' => 0,
            'skipped' => 0,
            'errors' => 0,
            'errorDetails' => '',
        ]);
    }

    public function testDataCiteFailureAlertContainsEscapedError(): void
    {
        $mailer = $this->createMock(MailerInterface::class);
        $mailer->expects(self::once())->method('send')->with(self::callback(
            static function (Email $email): bool {
                return $email->getTo()[0]->getAddress() === 'admin@example.test'
                    && str_contains($email->getSubject(), 'registration')
                    && str_contains($email->getHtmlBody(), '10.1234/example')
                    && str_contains($email->getHtmlBody(), '422: &lt;invalid XML&gt;')
                    && !str_contains($email->getHtmlBody(), '<invalid XML>')
                    && str_contains($email->getTextBody(), 'invalid XML');
            }
        ));
        $this->service($mailer)->sendDataCiteFailureAlert('10.1234/example', 'registration', '422: <invalid XML>');
    }

    public function testDataCiteFailureAlertRejectsEmptyAdminList(): void
    {
        $service = new MailService(
            $this->createStub(EntityManagerInterface::class),
            $this->createStub(MailerInterface::class),
            new ParameterBag(['kernel.project_dir' => sys_get_temp_dir(), 'admin_email' => '']),
        );
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('ADMIN_EMAIL is empty');
        $service->sendDataCiteFailureAlert('10.1234/example', 'registration', 'failure');
    }

    public function testDataCiteFailureAlertSendsToEachConfiguredAdmin(): void
    {
        $recipients = [];
        $mailer = $this->createMock(MailerInterface::class);
        $mailer->expects(self::exactly(2))->method('send')->willReturnCallback(
            static function (Email $email) use (&$recipients): void {
                $recipients[] = $email->getTo()[0]->getAddress();
            }
        );
        $service = new MailService(
            $this->createStub(EntityManagerInterface::class),
            $mailer,
            new ParameterBag([
                'kernel.project_dir' => sys_get_temp_dir(),
                'frontend_link' => 'https://example.test',
                'noreply' => ['noreply@example.test'],
                'admin_email' => 'first@example.test, second@example.test, first@example.test',
            ]),
        );
        $service->sendDataCiteFailureAlert('10.1234/example', 'update', '422 response');
        self::assertSame(['first@example.test', 'second@example.test'], $recipients);
    }
}
