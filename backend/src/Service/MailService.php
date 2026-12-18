<?php
namespace App\Service;

use App\Entity\DataSet;
use App\Entity\MailToken;
use App\Entity\User;
use App\Exception\UserNotFoundException;
use DateInterval;
use DateTime;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBagInterface;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\RawMessage;

/**
 * MailService - Centralized email notification system for user and dataset management
 *
 * Email Verification & Validation Methods:
 * - sendTokenMail()                       : Send email address verification token to new user
 * - sendWaitingForApprovalMail()          : Notify admin of pending user account awaiting approval
 *
 * Account Status Notification Methods:
 * - sendMasterValidateUserMail()          : Send account approval notification to user
 * - sendRemovedAccountEmail()             : Send account deletion confirmation to user
 * - sendResetPasswordEmail()              : Send password reset link with token
 * - sendResetPasswordSuccessEmail()       : Confirm successful password reset
 * - sendRoleChangedMail()                 : Notify user of role change (ADMIN/RESEARCHER/USER)
 *
 * ORCID Integration Methods:
 * - sendOrcidTokenToReplace()             : Send ORCID replacement token for account migration
 * - sendOrcidSubChangeEmail()             : Confirm ORCID sub replacement completed
 *
 * Dataset Notification Methods:
 * - sendDatasetDeletionRequest()          : Send dataset deletion request to admins
 * - sendDatasetDeletionConfirmation()     : Send dataset deletion confirmation to authors and admins
 * - sendDatasetReviewNotification()       : Notify authors of review decision (approved/rejected)
 * - sendDatasetCreationNotification()     : Notify reviewers of new/updated dataset in their research field
 * - sendDatasetSubscriptionNotification() : Notify subscribers of a newly published dataset
 * - sendRequestOpenAccessNotification()   : Notify dataset authors when a user requests access
 * - sendDatasetAccessGrant()              : Notify user that access to a dataset has been granted
 * - sendDatasetAccessGrantToken()         : Send tokenized access-grant link to a non-user
 * - sendDatasetAccessRevokedNotification(): Notify user that previously granted access was revoked
 * - sendAddAuthorRequestNotification()    : Notify authors about a request to be added as author
 * - sendAuthorAddedNotification()         : Notify a user they were added as an author
 * - sendEmbargoLiftedNotification()       : Notify dataset authors when their embargo is lifted
 * - sendResponseMessageRequest()          : Send a response email for a dataset access/add-author request
 * - sendDatasetAccessToken()              : Send a dataset access token to the authors
 * - notifyAuthor()                        : Notify authors that a dataset was created
 * - notifyAuthorVersion()                 : Notify authors about a new dataset version
 *
 * Message Methods:
 * - sendMessageNotification()             : Deliver message-center notifications by email
 *
 * ROR update Methods:
 * - sendRORSyncReport()                   : Send the ROR synchronization report to admins
 * - sendDataCiteFailureAlert()            : Notify configured admins of a failed DataCite operation
 *
 * Private helpers (email rendering):
 * - renderEmail()                         : Shared table-based layout (logo, heading, body, buttons, footer)
 * - button()                              : "Bulletproof" CTA button, every style inline (Gmail/Outlook safe)
 * - p()                                   : Paragraph with inline styles
 * - deliver()                             : Build the Email (HTML + plain-text fallback) and send it
 * - htmlToText()                          : Derive a plain-text alternative from the HTML
 * - e()                                   : HTML-escape a value for output
 *
 * Design rules for email HTML:
 * - Everything essential (colors, padding, button) is INLINE. Gmail and Outlook may drop or
 *   rewrite <style> blocks, so the <style> block is only a progressive enhancement.
 * - Layout uses tables (no flexbox, no <button>) for compatibility with Outlook.
 * - Values are escaped only when written into HTML, never before database lookups or
 *   when used as a recipient/subject.
 * - The logo is embedded as an inline CID image (see constructor).
 */
class MailService
{
    private const COLOR_PRIMARY = '#007BFF';
    private const COLOR_SUCCESS = '#28a745';

    private MailerInterface $mailer;

    public function __construct(
        private EntityManagerInterface $entityManager,
        MailerInterface $mailer,
        private ParameterBagInterface $params,
        private ?UserDomainFinder $userDomainFinder = null,
    ) {
        // Every outgoing mail gets the logo attached as an inline CID image
        $logoPath = $this->getLogoPath();
        $this->mailer = new class($mailer, $logoPath) implements MailerInterface {
            public function __construct(private MailerInterface $inner, private string $logoPath)
            {
            }

            public function send(RawMessage $message, ?Envelope $envelope = null): void
            {
                if ($message instanceof Email && is_file($this->logoPath)
                    && str_contains((string) $message->getHtmlBody(), 'cid:ordar-logo')) {
                    $message->embedFromPath($this->logoPath, 'ordar-logo', 'image/png');
                }
                $this->inner->send($message, $envelope);
            }
        };
    }

    // ------------------------------------------------------------------
    // Rendering helpers
    // ------------------------------------------------------------------

    private function getLogoPath(): string
    {
        return $this->params->get('kernel.project_dir') . '/public/images/logo.png';
    }

    /**
     * Logo tag (inline CID image) or a text fallback when the file is missing.
     */
    private function getLogoHtml(): string
    {
        if (is_file($this->getLogoPath())) {
            return '<img src="cid:ordar-logo" alt="ORDaR Logo" width="200" style="display: block; margin: 0 auto 20px auto; width: 200px; max-width: 100%; height: auto; border: 0;">';
        }

        return '<h2 style="color: ' . self::COLOR_PRIMARY . '; margin: 0 0 20px 0;">ORDaRv2</h2>';
    }

    /**
     * Minimal <style> block. Only a progressive enhancement: nothing essential depends on it.
     */
    private function getEmailStyles(): string
    {
        return <<<CSS
        body { margin: 0; padding: 0; font-family: Arial, sans-serif; background-color: #f4f4f4; }
        img { border: 0; }
        a { text-decoration: none; }
        CSS;
    }

    /** Escape a value for safe output inside HTML (text or attribute). */
    private function e(mixed $value): string
    {
        return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /** Paragraph with inline styles. $html must already be escaped. */
    private function p(string $html, string $extraStyle = ''): string
    {
        return '<p style="color: #555555; font-size: 16px; line-height: 1.5; margin: 0 0 16px 0; ' . $extraStyle . '">' . $html . '</p>';
    }

    /**
     * Bulletproof call-to-action button: table + bgcolor + fully inline styles.
     * Survives Gmail's <style> stripping and dark-mode color rewriting far better than a CSS class.
     */
    private function button(string $url, string $label, string $color = self::COLOR_SUCCESS): string
    {
        $url = $this->e($url);
        $label = $this->e($label);

        return <<<HTML
        <table role="presentation" align="center" border="0" cellspacing="0" cellpadding="0" style="margin: 20px auto 0 auto;">
            <tr>
                <td align="center" bgcolor="$color" style="border-radius: 5px; background-color: $color;">
                    <a href="$url" target="_blank" style="display: inline-block; padding: 12px 25px; font-family: Arial, sans-serif; font-size: 16px; font-weight: bold; line-height: 1.2; color: #ffffff !important; text-decoration: none; border-radius: 5px; background-color: $color;"><span style="color: #ffffff;">$label</span></a>
                </td>
            </tr>
        </table>
        HTML;
    }

    /**
     * Shared email layout. All arguments are HTML and must already be escaped.
     */
    private function renderEmail(string $heading, string $body, string $buttons = '', ?string $footer = null): string
    {
        $logoHtml = $this->getLogoHtml();
        $styles = $this->getEmailStyles();
        $footerHtml = $footer !== null
            ? '<div style="margin-top: 20px; font-size: 12px; color: #999999;">' . $footer . '</div>'
            : '';

        return <<<HTML
        <!DOCTYPE html>
        <html lang="en">
        <head>
            <meta charset="utf-8">
            <meta name="viewport" content="width=device-width, initial-scale=1">
            <meta name="color-scheme" content="light only">
            <meta name="supported-color-schemes" content="light only">
            <title>ORDaRv2</title>
            <style>$styles</style>
        </head>
        <body style="margin: 0; padding: 0; background-color: #f4f4f4; font-family: Arial, sans-serif;">
            <table role="presentation" width="100%" border="0" cellspacing="0" cellpadding="0" bgcolor="#f4f4f4" style="background-color: #f4f4f4;">
                <tr>
                    <td align="center" style="padding: 20px 10px;">
                        <table role="presentation" width="100%" border="0" cellspacing="0" cellpadding="0" bgcolor="#ffffff" style="max-width: 500px; background-color: #ffffff; border-radius: 10px;">
                            <tr>
                                <td align="center" style="padding: 30px; font-family: Arial, sans-serif; text-align: center;">
                                    $logoHtml
                                    <h1 style="color: #333333; font-size: 24px; margin: 0 0 16px 0;">$heading</h1>
                                    $body
                                    $buttons
                                    $footerHtml
                                    <div style="margin-top: 20px; font-size: 12px; color: #999999;"> This email was automatically generated by ORDaRv2. </div>
                                </td>
                            </tr>
                        </table>
                    </td>
                </tr>
            </table>
        </body>
        </html>
        HTML;
    }

    /**
     * Derive a plain-text alternative from the HTML (links become "label: url").
     */
    private function htmlToText(string $html): string
    {
        $html = preg_replace('#<(style|head)\b.*?</\1>#is', '', $html) ?? $html;
        $html = preg_replace_callback(
            '#<a\b[^>]*href="([^"]*)"[^>]*>(.*?)</a>#is',
            fn(array $m) => trim(strip_tags($m[2])) . ': ' . $m[1],
            $html
        ) ?? $html;
        $html = preg_replace('#<(br|/p|/h1|/h2|/tr|/table|/div)\b[^>]*>#i', "\n", $html) ?? $html;

        $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $lines = array_map('trim', explode("\n", $text));

        return trim(preg_replace("/\n{3,}/", "\n\n", implode("\n", $lines)) ?? $text);
    }

    /** Build and send one email with an HTML body and a plain-text fallback. */
    private function deliver(string $to, string $subject, string $html, ?string $text = null): void
    {
        $email = (new Email())
            ->from($this->params->get('noreply')[0])
            ->to($to)
            ->subject($subject)
            ->html($html)
            ->text($text ?? $this->htmlToText($html));

        $this->mailer->send($email);
    }

    private function frontendUrl(string $path = ''): string
    {
        return rtrim((string) $this->params->get('frontend_link'), '/') . $path;
    }

    private function datasetUrl(string $doi, array $query = []): string
    {
        $url = $this->frontendUrl('/data/show/' . $doi);
        return $query ? $url . '?' . http_build_query($query) : $url;
    }

    private function datasetTitle(DataSet $dataset): string
    {
        return (string) ($dataset->getMetadata()['title'] ?? 'Unknown');
    }

    /** Unique, non-empty author emails of a dataset. */
    private function getAuthorEmails(DataSet $dataset): array
    {
        $emails = [];
        foreach ($dataset->getUsers() as $author) {
            $email = $author->getEmail();
            if ($email) {
                $emails[] = $email;
            }
        }
        return array_values(array_unique($emails));
    }

    /** Emails of every user having ROLE_ADMIN. */
    private function getAdminEmails(): array
    {
        $emails = [];
        foreach ($this->entityManager->getRepository(User::class)->findAll() as $user) {
            if (in_array('ROLE_ADMIN', $user->getRoles(), true)) {
                $emails[] = $user->getEmail();
            }
        }
        return $emails;
    }

    /** Emails listed in the admin_email parameter (comma separated). */
    private function getConfiguredAdminEmails(): array
    {
        return array_values(array_filter(array_map('trim', explode(',', (string) $this->params->get('admin_email')))));
    }

    // ------------------------------------------------------------------
    // Account emails
    // ------------------------------------------------------------------

    /**
     * Sends a verification email with the token
     * @throws UserNotFoundException
     */
    public function sendTokenMail(string $user_mail): void
    {
        $userRepo = $this->entityManager->getRepository(User::class);
        $mailTokenRepo = $this->entityManager->getRepository(MailToken::class);

        /** @var User|null $user */
        $user = $userRepo->findOneBy(['email' => $user_mail]);
        if (\is_null($user)) {
            throw new UserNotFoundException();
        }

        $existingToken = $mailTokenRepo->findOneBy(['user' => $user]);
        if (!\is_null($existingToken)) {
            $this->entityManager->remove($existingToken);
            $this->entityManager->flush();
            $this->entityManager->clear();
            /** @var User $user */
            $user = $userRepo->findOneBy(['email' => $user_mail]);
        }

        $token = \bin2hex(random_bytes(64));
        $expirationDate = (new DateTimeImmutable())->add(new DateInterval('PT30M'));

        $tokenRow = new MailToken();
        $tokenRow->setExpiration($expirationDate);
        $tokenRow->setUser($user);
        $tokenRow->setToken($token);
        $this->entityManager->persist($tokenRow);
        $this->entityManager->flush();

        $html = $this->renderEmail(
            'Verify your email',
            $this->p('Thank you for registering with ORDaR! Click the button below to verify your email address. This link will expire in 30 minutes.'),
            $this->button($this->frontendUrl('/mail/validation?token=' . $token), 'Verify my email'),
            'If you did not create an account, please ignore this email.'
        );

        $this->deliver($user->getEmail(), '[ORDaRv2] Registration', $html);
    }

    /**
     * Send an account approval notification email to the user.
     *
     * @param string $user_mail Recipient email address
     */
    public function sendMasterValidateUserMail($user_mail): void
    {
        $html = $this->renderEmail(
            'Verification',
            $this->p('Your account on the ORDaR application has been approved by an administrator.'),
            '',
            'You can now log in to the application.'
        );

        $this->deliver((string) $user_mail, '[ORDaRv2] Verification', $html);
    }

    /**
     * Send an account deletion confirmation email to the user.
     *
     * @param string $user_mail Recipient email address
     */
    public function sendRemovedAccountEmail($user_mail): void
    {
        $html = $this->renderEmail(
            'Deletion',
            $this->p('Your account has been permanently deleted from the ORDaR application 👋'),
            '',
            'You can no longer access the ORDaR application.'
        );

        $this->deliver((string) $user_mail, '[ORDaRv2] Deletion', $html);
    }

    /**
     * Send a password reset email containing a clickable reset link with token.
     *
     * @param string $email Recipient email address
     * @param string $token Password reset token
     */
    public function sendResetPasswordEmail($email, $token): void
    {
        $html = $this->renderEmail(
            'Password Reset',
            $this->p('A password reset request has been received. Click the button below to reset your password. This link will expire in 30 minutes.'),
            $this->button($this->frontendUrl('/reinitialisation?token=' . rawurlencode((string) $token)), 'Reset my password'),
            'If you did not request this, please ignore this email.'
        );

        $this->deliver((string) $email, '[ORDaRv2] Password Reset', $html);
    }

    /**
     * Send a confirmation email after a successful password reset.
     *
     * @param string $email Recipient email address
     */
    public function sendResetPasswordSuccessEmail($email): void
    {
        $html = $this->renderEmail(
            'Password Reset',
            $this->p('Your password has been successfully reset.')
        );

        $this->deliver((string) $email, '[ORDaRv2] Password Reset', $html);
    }

    /**
     * Send an email with a link to confirm ORCID account linking.
     *
     * @param string $email          Recipient email address
     * @param string $tokenToReplace ORCID replacement confirmation token
     */
    public function sendOrcidTokenToReplace(string $email, string $tokenToReplace): void
    {
        $html = $this->renderEmail(
            'ORDaR / ORCID Link',
            $this->p('Click the button below to link your ORCID account. This link will expire in 30 minutes.'),
            $this->button($this->frontendUrl('/link/orcid?token=' . rawurlencode($tokenToReplace)), 'Link my ORCID account'),
            'If you did not request this, please ignore this email.'
        );

        $this->deliver($email, '[ORDaRv2] Link your ORCID account', $html);
    }

    /**
     * Send a confirmation email after the ORCID sub has been linked/replaced.
     *
     * @param string $email Recipient email address
     */
    public function sendOrcidSubChangeEmail($email): void
    {
        $html = $this->renderEmail(
            'ORDaR / ORCID Link',
            $this->p('Your ORCID account has been successfully linked.'),
            '',
            'You can now use your ORCID account to log in to ORDaR.'
        );

        $this->deliver((string) $email, '[ORDaRv2] Link your ORCID account', $html);
    }

    /**
     * Send a notification email to an admin when a new user is waiting for approval.
     * Includes user details in a formatted HTML table.
     *
     * @param string      $email     Admin email address
     * @param string      $lastname  New user's last name
     * @param string      $firstname New user's first name
     * @param string      $mail      New user's email
     * @param string|null $role      Requested role
     */
    public function sendWaitingForApprovalMail($email, $lastname, $firstname, $mail, $role = null): void
    {
        $roleDisplay = $role ?: 'Not specified';

        $th = 'border: 1px solid #dddddd; padding: 8px; text-align: left; background-color: ' . self::COLOR_PRIMARY . '; color: #ffffff; font-size: 14px; width: 35%;';
        $td = 'border: 1px solid #dddddd; padding: 8px; text-align: left; color: #555555; font-size: 14px; word-break: break-word;';
        $rows = [
            'Last name' => $lastname,
            'First name' => $firstname,
            'Email' => $mail,
            'Requested role' => $roleDisplay,
        ];

        $rowsHtml = '';
        foreach ($rows as $label => $value) {
            $rowsHtml .= '<tr><th style="' . $th . '">' . $this->e($label) . '</th><td style="' . $td . '">' . $this->e($value) . '</td></tr>';
        }

        $body = $this->p('A new user has created an account on the site. Please review their information and approve the account.')
            . '<table role="presentation" width="100%" border="0" cellspacing="0" cellpadding="0" style="width: 100%; border-collapse: collapse; margin-top: 20px;">' . $rowsHtml . '</table>';

        $html = $this->renderEmail(
            'New user to approve',
            $body,
            $this->button($this->frontendUrl('/administration'), 'Access administration'),
            'This email is automatically generated.'
        );

        $this->deliver(
            (string) $email,
            '[ORDaRv2] New user pending approval',
            $html,
            "A new user is awaiting your approval on ORDaR.\n\nLast name: $lastname\nFirst name: $firstname\nEmail: $mail\nRequested role: $roleDisplay\n\n"
                . $this->frontendUrl('/administration')
        );
    }

    /**
     * Send a notification email when a user's role has been changed.
     *
     * @param string $email   Recipient email address
     * @param string $newRole The new role assigned to the user
     */
    public function sendRoleChangedMail($email, $newRole): void
    {
        $newRoleDisplay = match ($newRole) {
            'restricted admin' => 'scientific officer',
            'researcher' => 'User',
            default => (string) $newRole,
        };

        $html = $this->renderEmail(
            'Role Changed',
            $this->p('Your role on ORDaR has been changed to <b>' . $this->e($newRoleDisplay) . '</b>.')
        );

        $this->deliver((string) $email, '[ORDaRv2] Role Changed', $html);
    }

    // ------------------------------------------------------------------
    // Dataset emails
    // ------------------------------------------------------------------

    /**
     * Send dataset deletion request email to all admins (and restricted admins of the user's fields)
     *
     * @param string $datasetDOI Dataset DOI
     * @param string $message    Message from user
     * @param string $user_email Email of user requesting deletion
     * @throws UserNotFoundException
     */
    public function sendDatasetDeletionRequest($datasetDOI, $message, $user_email): void
    {
        /** @var User|null $sendingUser */
        $sendingUser = $this->entityManager->getRepository(User::class)->findOneBy(['email' => $user_email]);
        if (\is_null($sendingUser)) {
            throw new UserNotFoundException();
        }

        $restrictedAdmins = $this->userDomainFinder?->findRestrictedAdminEmails($sendingUser->getResearchField() ?? []) ?? [];
        $adminEmailList = array_values(array_unique(array_merge($this->getAdminEmails(), $restrictedAdmins)));

        $fullname = $this->e($sendingUser->getName() . ' ' . $sendingUser->getFirstname());

        $body = $this->p("<b>$fullname</b> has requested deletion of dataset with DOI: <b>" . $this->e($datasetDOI) . '</b>.')
            . $this->p("Message from $fullname:")
            . $this->p('"' . nl2br($this->e($message)) . '"', 'font-style: italic; color: #4b87c7;');

        $html = $this->renderEmail(
            'Dataset Deletion Request',
            $body,
            $this->button($this->datasetUrl((string) $datasetDOI), 'View Dataset')
        );

        foreach ($adminEmailList as $adminEmail) {
            $this->deliver($adminEmail, '[ORDaRv2] Dataset Deletion Request', $html);
        }
    }

    /**
     * Send a dataset deletion confirmation email to all admins and authors.
     *
     * @param string $datasetDoi The deleted dataset DOI
     * @param iterable<User> $users Authors of the deleted dataset
     */
    public function sendDatasetDeletionConfirmation($datasetDoi, $users, $draft = false): void
    {
        // If the dataset is a draft, we do not notify admins, only authors. Otherwise, notify both.
        if (!$draft) {
            $emailList = $this->getAdminEmails();
        }
        else{
            $emailList = [];
        }

        foreach ($users as $user) {
            $userEmail = $user->getEmail();
            if ($userEmail) {
                $emailList[] = $userEmail;
            }
        }

        $html = $this->renderEmail(
            'Dataset Deletion',
            $this->p('<b>' . $this->e($datasetDoi) . '</b> was successfully deleted.')
        );

        foreach (array_unique($emailList) as $emailAddress) {
            $this->deliver($emailAddress, '[ORDaRv2] Dataset Deletion Confirmation', $html);
        }
    }

    /**
     * Send a review decision notification email to all dataset authors.
     *
     * @param DataSet     $dataset The reviewed dataset
     * @param bool        $status  True if approved, false if rejected
     * @param string|null $message Optional rejection reasons (newline-separated)
     */
    public function sendDatasetReviewNotification($dataset, bool $status, ?string $message): void
    {
        $datasetId = 'https://doi.org/' . $dataset->getDoi();
        $emailMessage = $status ? 'was successfully reviewed.' : 'was not approved because :';

        $reasonsHtml = '';
        foreach (explode("\n", (string) $message) as $reason) {
            if (trim($reason) === '') {
                continue;
            }
            $reasonsHtml .= $this->p($this->e(trim($reason)));
        }

        $body = $this->p('<b>' . $this->e($datasetId) . '</b>')
            . $this->p('Your dataset ' . $emailMessage)
            . $reasonsHtml;

        $html = $this->renderEmail('Review decision for the dataset', $body);

        foreach ($this->getAuthorEmails($dataset) as $emailAddress) {
            $this->deliver($emailAddress, '[ORDaRv2] Dataset Review Notification', $html);
        }
    }

    /**
     * Notify reviewers whose research field matches the dataset's categories.
     *
     * @param DataSet $dataset The newly created (or updated) dataset
     * @param bool    $update  Whether this is an update notification (default: false)
     */
    public function sendDatasetCreationNotification($dataset, $update = false): void
    {
        $action = $update ? 'updated' : 'created';

        $categoryIds = $dataset->getCategories()->map(fn($c) => $c->getId())->toArray();
        $authorEmails = array_column($dataset->getMetadata()['auteur'] ?? [], 'email');

        $reviewerEmails = [];
        foreach ($this->entityManager->getRepository(User::class)->findAll() as $reviewer) {
            if (!in_array('ROLE_REVIEWER', $reviewer->getRoles(), true)) {
                continue; // not a reviewer
            }
            if (in_array($reviewer->getEmail(), $authorEmails, true)) {
                continue; // reviewer is also an author
            }
            if (!array_intersect($categoryIds, $reviewer->getResearchField() ?? [])) {
                continue; // reviewer is not interested in these categories
            }
            $reviewerEmails[] = $reviewer->getEmail();
        }

        $datasetId = 'https://doi.org/' . $dataset->getDoi();

        $body = $this->p("A new Dataset was $action : <b>" . $this->e($datasetId) . '</b>')
            . $this->p('You can review it by going to your reviewer dashboard.');

        $html = $this->renderEmail(
            'Dataset ' . $action,
            $body,
            $this->button($this->frontendUrl('/review'), 'Go to reviewer dashboard')
        );

        foreach (array_unique($reviewerEmails) as $emailAddress) {
            $this->deliver($emailAddress, '[ORDaRv2] New Dataset ' . ucfirst($action) . ' in Your Research Field', $html);
        }
    }

    /**
     * Notify a specific list of subscribers about a dataset (author/domain subscriptions).
     *
     * @param DataSet $dataset
     * @param array   $emails  List of ['email' => string, 'authors' => string[], 'categories' => string[]]
     */
    public function sendDatasetSubscriptionNotification(DataSet $dataset, array $emails, bool $notifyOpen = false): void
    {
        if (empty($emails)) {
            return;
        }

        $datasetId = 'https://doi.org/' . $dataset->getDoi();
        $message = $notifyOpen
            ? 'A dataset matching your subscription is now open access:'
            : 'A new dataset was created:';

        $esc = fn(array $list) => implode(', ', array_map(fn($v) => $this->e($v), $list));
        $button = $this->button($this->datasetUrl((string) $dataset->getDoi()), 'View dataset');

        foreach ($emails as $recipient) {
            $authors = $recipient['authors'] ?? [];
            $categories = $recipient['categories'] ?? [];

            $reasons = [];
            if ($authors) {
                $reasons[] = 'you follow the author(s) <b>' . $esc($authors) . '</b>';
            }
            if ($categories) {
                $reasons[] = 'you subscribed to the scientific domain(s) <b>' . $esc($categories) . '</b>';
            }
            $reasonHtml = $reasons
                ? 'This dataset matches your subscriptions because ' . implode(' and ', $reasons) . '.'
                : 'This dataset matches one of your subscriptions.';

            $body = $this->p($message . ' <b>' . $this->e($datasetId) . '</b>') . $this->p($reasonHtml);

            $html = $this->renderEmail(
                'New dataset matching your subscription',
                $body,
                $button,
            );

            $subjectParts = array_merge($authors, $categories);
            $this->deliver(
                $recipient['email'],
                '[ORDaRv2] New Dataset Matching Your Subscription : ' . implode(', ', $subjectParts),
                $html
            );
        }
    }

    /**
     * Notify dataset authors when someone requests access to their dataset.
     *
     * @param DataSet   $dataset      The dataset for which access is requested
     * @param User|null $user         The requesting user (null if not logged in)
     * @param string    $message      The message provided by the requester
     * @param string    $userEmail    The requester's email
     * @param string    $userFullName The requester's full name
     */
    public function sendRequestOpenAccessNotification($dataset, ?User $user, string $message, string $userEmail, string $userFullName): void
    {
        $doi = (string) $dataset->getDoi();
        $viewUrl = $this->datasetUrl($doi);

        $requester = $user ? (string) $user->getId() : rawurlencode($userEmail);
        $grantUrl = $this->frontendUrl('/grant-access/' . $doi . '/' . $requester . '/' . urlencode($userFullName));

        $messageHtml = trim($message) === ''
            ? 'No message provided.'
            : 'Message : ' . nl2br($this->e($message));

        $body = $this->p('The user <b>' . $this->e($userFullName) . '</b> has requested access to your dataset : <b>' . $this->e($this->datasetTitle($dataset)) . '</b>.')
            . $this->p($messageHtml);

        $html = $this->renderEmail(
            'Open Access Request Received',
            $body,
            $this->button($grantUrl, 'Go to access request')
                . $this->button($viewUrl, 'View Dataset')
        );

        foreach ($this->getAuthorEmails($dataset) as $authorEmail) {
            $this->deliver($authorEmail, '[ORDaRv2] Open Access Request', $html);
        }
    }

    /**
     * Notify a user that they were granted access to a dataset.
     *
     * @param DataSet $dataset The dataset to which access was granted
     * @param User    $user    The user who was granted access
     */
    public function sendDatasetAccessGrant($dataset, $user): void
    {
        $html = $this->renderEmail(
            'Access Granted',
            $this->p('An author of the dataset "<b>' . $this->e($this->datasetTitle($dataset)) . '</b>" has granted you access to it.'),
            $this->button($this->datasetUrl((string) $dataset->getDoi()), 'View Dataset')
        );

        $this->deliver($user->getEmail(), '[ORDaRv2] Access Granted', $html);
    }

    /**
     * Notify a visitor who is not a user that they were granted access, with a token link.
     *
     * @param DataSet $dataset   The dataset to which access was granted
     * @param string  $userEmail The email of the visitor who was granted access
     * @param string  $token     The access grant token to include in the link
     */
    public function sendDatasetAccessGrantToken(DataSet $dataset, string $userEmail, string $token): void
    {
        $body = $this->p('An author of the dataset "<b>' . $this->e($this->datasetTitle($dataset)) . '</b>" has granted you access to it.')
            . $this->p('You can <b>ONLY</b> view this dataset using the following link.')
            . $this->p('Please, never share this link with anyone as it provides direct access to the dataset without authentication.');

        $html = $this->renderEmail(
            'Access Granted',
            $body,
            $this->button($this->datasetUrl((string) $dataset->getDoi(), ['token' => $token]), 'View Dataset')
        );

        $this->deliver($userEmail, '[ORDaRv2] Access Granted', $html);
    }

    /**
     * Notify a user that their access to a dataset was revoked.
     *
     * @param DataSet $dataset   The dataset to which access was revoked
     * @param string  $userEmail The email of the user whose access was revoked
     */
    public function sendDatasetAccessRevokedNotification(DataSet $dataset, string $userEmail): void
    {
        $body = $this->p('An author of the dataset "<b>' . $this->e($this->datasetTitle($dataset)) . '</b>" has revoked your access to it.')
            . $this->p('If you think this is a mistake, please contact the dataset authors for more information.');

        $html = $this->renderEmail('Access Revoked', $body);

        $this->deliver($userEmail, '[ORDaRv2] Access Revoked', $html);
    }

    /**
     * Notify dataset authors that a user asks to be added as an author.
     *
     * @param DataSet $dataset The dataset for which author addition is requested
     * @param User    $user    The user who made the request
     * @param string  $message The message provided by the user
     */
    public function sendAddAuthorRequestNotification(DataSet $dataset, User $user, string $message): void
    {
        $doi = (string) $dataset->getDoi();
        $fullName = $user->getFirstname() . ' ' . $user->getName();
        $grantUrl = $this->frontendUrl('/addAuthor/' . $doi . '/' . $user->getId() . '/' . urlencode($fullName));

        $body = $this->p('The user : <b>' . $this->e($fullName) . '</b> has requested to be added as an author to your dataset "<b>' . $this->e($this->datasetTitle($dataset)) . '</b>".')
            . $this->p('Message from the requester :')
            . $this->p(nl2br($this->e($message)));

        $html = $this->renderEmail(
            'Request to be added as author',
            $body,
            $this->button($grantUrl, 'Go to access request')
                . $this->button($this->datasetUrl($doi), 'View Dataset')
        );

        foreach ($this->getAuthorEmails($dataset) as $authorEmail) {
            $this->deliver($authorEmail, '[ORDaRv2] Request to be added as author', $html);
        }
    }

    /**
     * Notify a user that they were added as an author to a dataset.
     *
     * @param DataSet $dataset The dataset
     * @param User    $user    The user who was added as an author
     */
    public function sendAuthorAddedNotification(DataSet $dataset, User $user): void
    {
        $html = $this->renderEmail(
            'You have been added as an author',
            $this->p('You have been added as an author to the dataset "<b>' . $this->e($this->datasetTitle($dataset)) . '</b>".'),
            $this->button($this->datasetUrl((string) $dataset->getDoi()), 'View Dataset')
        );

        $this->deliver($user->getEmail(), '[ORDaRv2] You have been added as an author', $html);
    }

    /**
     * Notify dataset authors when the embargo is lifted.
     *
     * @param DataSet $dataset The dataset whose embargo has been lifted
     */
    public function sendEmbargoLiftedNotification(DataSet $dataset): void
    {
        $authorEmails = $this->getAuthorEmails($dataset);
        if (empty($authorEmails)) {
            return;
        }

        $html = $this->renderEmail(
            'Embargo Lifted',
            $this->p('The embargo on your dataset "<b>' . $this->e($this->datasetTitle($dataset)) . '</b>" has been lifted. It is now publicly available as Open Access.'),
            $this->button($this->datasetUrl((string) $dataset->getDoi()), 'View Dataset'),
        );

        foreach ($authorEmails as $emailAddress) {
            $this->deliver($emailAddress, '[ORDaRv2] Embargo Lifted', $html);
        }
    }

    /**
     * Send the response to an access / add-author request, with a link to retry the request.
     *
     * @param string $senderName     The name of the user who responded
     * @param string $recipientEmail The email of the user who made the original request
     * @param string $content        The content of the response message
     * @param string $subject        The subject of the email
     * @param string $datasetDOI     The DOI of the dataset concerned
     */
    public function sendResponseMessageRequest(string $senderName, string $recipientEmail, string $content, string $subject, string $datasetDOI): void
    {
        $html = $this->renderEmail(
            $this->e($senderName) . ' replied to your request:',
            $this->p(nl2br($this->e($content))),
            $this->button($this->datasetUrl($datasetDOI), 'View Dataset to retry the request')
        );

        $this->deliver($recipientEmail, $subject, $html);
    }

    /**
     * Notify authors that a dataset was created.
     *
     * @param DataSet $dataset The dataset that has been created
     * @param int     $userId  The ID of the user that created the dataset
     */
    public function notifyAuthor(DataSet $dataset, int $userId): void
    {
        $this->notifyAuthorsOfChange($dataset, $userId, 'created');
    }

    /**
     * Notify authors that a dataset was updated (new version).
     *
     * @param DataSet $dataset         The dataset that has been updated
     * @param int     $userId          The ID of the user that updated the dataset
     * @param bool    $firstAuthorOnly Only notify metadata['auteur'][0] instead of all authors
     */
    public function notifyAuthorVersion(DataSet $dataset, int $userId, bool $firstAuthorOnly = false): void
    {
        $this->notifyAuthorsOfChange($dataset, $userId, 'updated', $firstAuthorOnly);
    }

    /**
     * Shared implementation of notifyAuthor() / notifyAuthorVersion().
     *
     * @param DataSet $dataset The dataset that has been created or updated
     * @param int     $userId  The ID of the user that created or updated
     * @param string $past 'created' or 'updated'
     * @param bool   $firstAuthorOnly Only notify metadata['auteur'][0] instead of all authors
     */
    private function notifyAuthorsOfChange(DataSet $dataset, int $userId, string $past, bool $firstAuthorOnly = false): void
    {
        $authorEmails = [];
        $actorName = '';
        foreach ($dataset->getUsers() as $author) {
            if ($author->getEmail()) {
                $authorEmails[] = $author->getEmail();
            }
            if ($author->getId() === $userId) {
                $actorName = $author->getFirstname() . ' ' . $author->getName();
            }
        }

        if ($firstAuthorOnly) {
            // First author as declared in the metadata, not the first linked user.
            $firstEmail = trim((string) ($dataset->getMetadata()['auteur'][0]['email'] ?? ''));
            $authorEmails = filter_var($firstEmail, FILTER_VALIDATE_EMAIL) ? [$firstEmail] : [];
        }

        $authorEmails = array_values(array_unique($authorEmails));
        if (empty($authorEmails)) {
            return;
        }

        $subject = '[ORDaRv2] Dataset ' . ucfirst($past) . ($actorName !== '' ? ' by ' . $actorName : '');
        $instruction = $past === 'created'
            ? 'Please review the details and make sure everything is correct.'
            : 'Please review the changes and make sure everything is correct.';

        $html = $this->renderEmail(
            "Your dataset has been $past",
            $this->p('Your dataset "<b>' . $this->e($this->datasetTitle($dataset)) . "</b>\" has been $past. $instruction"),
            $this->button($this->datasetUrl((string) $dataset->getDoi()), 'View Dataset')
        );

        foreach ($authorEmails as $emailAddress) {
            $this->deliver($emailAddress, $subject, $html);
        }
    }

    /**
     * Send the new access token link to the dataset authors.
     *
     * @param DataSet $dataset   The dataset for which the access token was created
     * @param string  $token     The access token (unhashed)
     * @param string  $tokenName The name of the access token
     */
    public function sendDatasetAccessToken(DataSet $dataset, string $token, string $tokenName): void
    {
        $authorEmails = $this->getAuthorEmails($dataset);
        if (empty($authorEmails)) {
            return;
        }

        $tokenUrl = $this->datasetUrl((string) $dataset->getDoi(), ['token' => $token]);

        $body = $this->p('A new access token "<b>' . $this->e($tokenName) . '</b>" has been created for your dataset "<b>' . $this->e($this->datasetTitle($dataset)) . '</b>".')
            . $this->p('You can use the following link to access the dataset:')
            . $this->p($this->e($tokenUrl), 'font-size: 13px; word-break: break-all;')
            . $this->p('Note that anyone with this link can access the dataset without authentication, so please keep it secure.')
            . $this->p('You will never be able to retrieve this link again, so please save it securely.');

        $html = $this->renderEmail(
            'New Access Token Created',
            $body,
            $this->button($tokenUrl, 'Access Dataset'),
        );

        foreach ($authorEmails as $emailAddress) {
            $this->deliver($emailAddress, '[ORDaRv2] New Access Token Created', $html);
        }
    }

    // ------------------------------------------------------------------
    // Messages & reports
    // ------------------------------------------------------------------

    /**
     * Send a notification email to a recipient when they receive a new message.
     *
     * @param string $senderEmail The email of the user who sent the message (may be empty)
     * @param string $recipientId The ID of the recipient user (or "ADMIN" for admin messages)
     * @param string $content     The content of the message
     * @param string $subject     The subject of the message
     */
    public function sendMessageNotification(string $senderEmail, string $recipientId, string $content, string $subject): void
    {
        if ($recipientId === 'ADMIN') {
            $recipientEmails = $this->getConfiguredAdminEmails();
            $senderLabel = $senderEmail !== '' ? $senderEmail : 'a new user';
            $greeting = 'Hello,';
        } else {
            $userRepo = $this->entityManager->getRepository(User::class);
            $sender = $userRepo->findOneBy(['email' => $senderEmail]);
            $recipient = $userRepo->find($recipientId);

            if (!$recipient) {
                throw new \Exception('Recipient not found');
            }
            if (!$sender) {
                $senderLabel = 'a user on ORDaRv2';
                $greeting = 'Hello,';
            }
            else{
                $senderLabel = $sender->getFirstname() . ' ' . $sender->getName();
                $greeting = 'Hello ' . $sender->getFirstname() . ',';
            }
            $recipientEmails = [$recipient->getEmail()];
        }

        $buttons = '';

        // "Reply via Email" only makes sense when we know who wrote the message
        if ($senderEmail !== '') {
            $mailto = 'mailto:' . rawurlencode($senderEmail)
                . '?subject=' . rawurlencode('[ORDaRv2] Reply to your message')
                . '&body=' . rawurlencode($greeting . "\n\nI am replying regarding your message on ORDaRv2.\n\n");
            $buttons .= $this->button($mailto, 'Reply via Email', self::COLOR_PRIMARY);
        }

        if ($subject === 'Scientific domain addition request') {
            $buttons .= $this->button($this->frontendUrl('/administration'), 'Go to admin page');
        }

        $html = $this->renderEmail(
            'New Message from ' . $this->e($senderLabel) . ' about : ' . $this->e($subject),
            $this->p(nl2br($this->e($content))),
            $buttons
        );

        foreach ($recipientEmails as $emailAddress) {
            $this->deliver($emailAddress, '[ORDaRv2] New Message Received', $html);
        }
    }

    /**
     * Send a report email after the ROR synchronization process is completed.
     *
     * @param array $stats Keys: processed, updated, unchanged, skipped, errors, errorDetails
     */
    public function sendRORSyncReport(array $stats): void
    {
        $details = $stats['errorDetails'] ?? '';
        if (is_array($details)) {
            $details = implode("\n", $details);
        }

        $body = $this->p('Processed Entities: ' . $this->e($stats['processed'] ?? 0))
            . $this->p('Updated Entities: ' . $this->e($stats['updated'] ?? 0))
            . $this->p('Unchanged Entities: ' . $this->e($stats['unchanged'] ?? 0))
            . $this->p('Skipped Entities: ' . $this->e($stats['skipped'] ?? 0))
            . $this->p('Errors Encountered: ' . $this->e($stats['errors'] ?? 0))
            . $this->p('Error Details: ' . nl2br($this->e($details)));

        $html = $this->renderEmail(
            'ROR Synchronization Report',
            $body,
            $this->button($this->frontendUrl('/administration'), 'Access administration'),
        );

        foreach ($this->getConfiguredAdminEmails() as $adminEmail) {
            $this->deliver($adminEmail, '[ORDaRv2] ROR Synchronization Report', $html);
        }
    }

    public function sendDataCiteFailureAlert(string $doi, string $operation, string $error): void
    {
        $recipients = array_unique($this->getConfiguredAdminEmails());
        if ($recipients === []) {
            throw new \RuntimeException('Cannot send DataCite failure alert: ADMIN_EMAIL is empty.');
        }

        $body = $this->p('DataCite ' . $this->e($operation) . ' failed. Automatic retries may follow.')
            . $this->p('Dataset DOI: ' . $this->e($doi))
            . $this->p('Error: ' . nl2br($this->e($error)));
        $html = $this->renderEmail('DataCite operation failed', $body, $this->button($this->datasetUrl($doi), 'View dataset'));

        foreach ($recipients as $recipient) {
            $this->deliver($recipient, '[ORDaRv2] DataCite ' . $operation . ' failed', $html);
        }
    }
}