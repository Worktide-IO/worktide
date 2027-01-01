<?php

declare(strict_types=1);

namespace App\Tests\Entity;

use App\Channels\Adapter\EmailGmail\EmailGmailAdapter;
use App\Entity\OutboundMessage;
use PHPUnit\Framework\TestCase;

final class OutboundMessageRecipientsTest extends TestCase
{
    public function testOnlyPlainAddressesOfTheKindReachTheAdapters(): void
    {
        $m = (new OutboundMessage())->setAdditionalRecipients([
            ['address' => 'a@example.test', 'kind' => 'cc'],
            ['address' => ' a@example.test ', 'kind' => 'cc'],
            ['address' => "x@example.test\r\nBcc: evil@example.test", 'kind' => 'cc'],
            ['address' => 'Name <n@example.test>', 'kind' => 'cc'],
            ['address' => 'b@example.test', 'kind' => 'bcc'],
            ['address' => 'c@example.test'],
            'garbage',
        ]);

        self::assertSame(['a@example.test'], $m->additionalAddresses('cc'));
        self::assertSame(['b@example.test'], $m->additionalAddresses('bcc'));
    }

    public function testGmailMessageCarriesCcAndBcc(): void
    {
        $m = (new OutboundMessage())->setRecipientRaw('to@example.test')->setSubject('S')->setBody('B')
            ->setAdditionalRecipients([['address' => 'a@example.test', 'kind' => 'cc'], ['address' => 'b@example.test', 'kind' => 'cc'], ['address' => 'z@example.test', 'kind' => 'bcc']]);
        $adapter = (new \ReflectionClass(EmailGmailAdapter::class))->newInstanceWithoutConstructor();
        $raw = (new \ReflectionMethod(EmailGmailAdapter::class, 'buildRfc822Message'))->invoke($adapter, $m, 'from@example.test');

        self::assertStringContainsString("Cc: a@example.test, b@example.test\r\n", $raw);
        self::assertStringContainsString("Bcc: z@example.test\r\n", $raw);
    }
}
