<?php

declare(strict_types=1);

namespace App\Tests\Service\Gmail;

use App\Domain\Enum\Account\AuthType;
use App\Domain\Enum\Mail\ThreadingMethod;
use App\Domain\Helper\AttachmentStorageHelper;
use App\Domain\Helper\RawMessageStorage;
use App\Entity\Mail\Account;
use App\Entity\Mail\Message;
use App\Entity\Mail\MessagePart;
use App\Entity\Mail\MessageThread;
use App\Entity\User\User;
use App\Infrastructure\Messaging\Message\PurgeRemoteMessagesMessage;
use App\Service\Gmail\GmailQuotaPacer;
use App\Service\Mail\AttachmentResolver;
use App\Service\Mail\GmailApiClient;
use App\Service\Mail\GraphApiClient;
use App\Service\Mail\MessagePurger;
use App\Service\Mail\RawMessageResolver;
use App\Service\OAuth\OAuthTokenManager;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

/**
 * A message Gmail carries for another account is fetched and deleted through
 * Gmail, as the account that carries it.
 *
 * Gmailify stores the message under the account it was for and names the Gmail
 * account in gmailCarrierAccount. Only the carrier holds the Gmail id and
 * grant for that copy, so Gmail calls for that message have to go through it.
 */
final class GmailCarriedMessageTest extends KernelTestCase
{
    private const string GMAIL_ID = 'gmail-carried-1';
    private const string CARRIER_TOKEN = 'carrier-access-token';

    private EntityManagerInterface $em;
    private Connection $connection;
    private Account $gmail;
    private Account $imapSibling;
    private Message $message;

    /** @var list<string> The Authorization header of every request made of Gmail. */
    private array $authorizations = [];

    protected function setUp(): void
    {
        self::bootKernel();

        $this->em         = self::getContainer()->get(EntityManagerInterface::class);
        $this->connection = self::getContainer()->get(Connection::class);

        $this->connection->beginTransaction();

        $user              = $this->seedUser();
        $this->gmail       = $this->seedGmail($user);
        $this->imapSibling = $this->seedImapSibling($user);
        $this->message     = $this->seedCarriedMessage();
    }

    protected function tearDown(): void
    {
        if (true === $this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }

        parent::tearDown();
    }

    public function testALazyAttachmentIsFetchedAsTheCarrier(): void
    {
        $part              = new MessagePart();
        $part->message     = $this->message;
        $part->filename    = 'invoice.pdf';
        $part->contentType = 'application/pdf';
        $part->disposition = 'attachment';
        $part->isInline    = false;
        $part->storagePath = 'gmail://attachment-1';
        $part->size        = 5;
        $this->message->addMessagePart($part);
        $this->em->persist($part);
        $this->em->flush();

        $resolver = new AttachmentResolver(
            self::getContainer()->get(AttachmentStorageHelper::class),
            $this->gmailClient(['size' => 5, 'data' => rtrim(strtr(base64_encode('%PDF-'), '+/', '-_'), '=')]),
            self::getContainer()->get(GraphApiClient::class),
            $this->em,
            new NullLogger(),
        );

        $path = $resolver->absolutePathFor($part);

        self::assertSame('%PDF-', file_get_contents($path));
        self::assertSame(['Authorization: Bearer ' . self::CARRIER_TOKEN], $this->authorizations);

        @unlink($path);
    }

    public function testTheRawSourceIsFetchedAsTheCarrier(): void
    {
        $raw = "From: sender@example.test\r\nSubject: About the invoice\r\n\r\nHello\r\n";

        $resolver = new RawMessageResolver(
            self::getContainer()->get(RawMessageStorage::class),
            $this->gmailClient(['id' => self::GMAIL_ID, 'raw' => rtrim(strtr(base64_encode($raw), '+/', '-_'), '=')]),
            self::getContainer()->get(GraphApiClient::class),
            $this->em,
            new NullLogger(),
        );

        $path = $resolver->absolutePathFor($this->message);

        self::assertNotNull($path, 'the source came from Gmail, not a reconstruction');
        self::assertSame(['Authorization: Bearer ' . self::CARRIER_TOKEN], $this->authorizations);

        @unlink($path);
    }

    /** Delete forever: the Gmail half of the job authenticates as the carrier. */
    public function testDeletingForeverAsksTheCarrierToDeleteItFromGmail(): void
    {
        self::getContainer()->get(MessagePurger::class)->purge([$this->message]);

        $gmailJobs = array_values(array_filter(
            $this->purgeJobs(),
            static fn (PurgeRemoteMessagesMessage $job): bool => [] !== $job->gmailIds,
        ));

        self::assertCount(1, $gmailJobs);
        self::assertSame((int) $this->gmail->id, $gmailJobs[0]->accountId);
        self::assertSame([self::GMAIL_ID], $gmailJobs[0]->gmailIds);
    }

    // ── fixture ──────────────────────────────────────────────────────────────

    /** @param array<string, mixed> $answer what Gmail answers to every request */
    private function gmailClient(array $answer): GmailApiClient
    {
        $http = new MockHttpClient(function (string $method, string $url, array $options) use ($answer): MockResponse {
            $this->authorizations[] = $options['normalized_headers']['authorization'][0] ?? '';

            return new MockResponse(json_encode($answer, JSON_THROW_ON_ERROR), [
                'response_headers' => ['content-type' => 'application/json'],
            ]);
        });

        return new GmailApiClient(
            $http,
            self::getContainer()->get(OAuthTokenManager::class),
            new GmailQuotaPacer(new MockClock()),
        );
    }

    /** @return list<PurgeRemoteMessagesMessage> */
    private function purgeJobs(): array
    {
        /** @var InMemoryTransport $transport */
        $transport = self::getContainer()->get('messenger.transport.export');

        $found = [];

        foreach ($transport->getSent() as $envelope) {
            if ($envelope->getMessage() instanceof PurgeRemoteMessagesMessage) {
                $found[] = $envelope->getMessage();
            }
        }

        return $found;
    }

    private function seedCarriedMessage(): Message
    {
        $thread                    = new MessageThread();
        $thread->account           = $this->imapSibling;
        $thread->subject           = 'About the invoice';
        $thread->normalizedSubject = 'about the invoice';
        $thread->threadingMethod   = ThreadingMethod::SubjectFallback;
        $thread->lastMessageAt     = new DateTimeImmutable('-1 hour');
        $thread->unreadCount       = 0;
        $thread->messageCount      = 1;
        $this->em->persist($thread);

        $message                      = new Message();
        $message->account             = $this->imapSibling;
        $message->gmailCarrierAccount = $this->gmail;
        $message->gmailId             = self::GMAIL_ID;
        $message->gmailLabelIds       = ['INBOX'];
        $message->subject             = 'About the invoice';
        $message->fromAddress         = 'sender@example.test';
        $message->messageId           = 'gmail-carried-1@example.test';
        $message->receivedAt          = new DateTimeImmutable('-1 hour');
        $message->hasAttachments      = true;
        $message->flags               = [];
        $thread->addMessage($message);
        $this->em->persist($message);
        $this->em->flush();

        return $message;
    }

    private function seedGmail(User $user): Account
    {
        $account                   = new Account();
        $account->usr              = $user;
        $account->name             = 'Gmail';
        $account->email            = 'gmail-carrier@example.test';
        $account->username         = uniqid('gmail-', true);
        $account->imapHost         = 'imap.gmail.com';
        $account->authType         = AuthType::OAuth2->value;
        $account->oauthProvider    = 'google';
        $account->oauthAccessToken = self::CARRIER_TOKEN;
        $account->oauthTokenExpiry = new DateTimeImmutable('+1 day');
        $account->mailEnabled      = true;
        $this->em->persist($account);
        $this->em->flush();

        return $account;
    }

    /** A password IMAP sibling with its own address: standard Gmailify setup. */
    private function seedImapSibling(User $user): Account
    {
        $account              = new Account();
        $account->usr         = $user;
        $account->name        = 'Work IMAP';
        $account->email       = 'me@work.test';
        $account->username    = uniqid('work-imap-', true);
        $account->imapHost    = 'imap.work.test';
        $account->authType    = AuthType::Password->value;
        $account->password    = 'x';
        $account->mailEnabled = true;
        $this->em->persist($account);
        $this->em->flush();

        return $account;
    }

    private function seedUser(): User
    {
        $user            = new User();
        $user->email     = 'gmail-carried-' . uniqid('', true) . '@example.test';
        $user->nameFirst = 'Gmail';
        $user->nameLast  = 'Carried';
        $user->roles     = ['ROLE_USER'];
        $user->password  = 'x';
        $this->em->persist($user);
        $this->em->flush();

        return $user;
    }
}
