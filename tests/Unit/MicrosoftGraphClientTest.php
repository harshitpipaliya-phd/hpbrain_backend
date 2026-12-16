<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Domain\Microsoft\MicrosoftException;
use App\Domain\Microsoft\MicrosoftGraphClient;
use App\Domain\Microsoft\TextExcerpt;
use Tests\TestCase;

/** Pure rules of the Microsoft connectors: validation, link safety, text handling. No network. */
final class MicrosoftGraphClientTest extends TestCase
{
    public function test_directory_accepts_guid_domain_and_the_three_keywords_only(): void
    {
        foreach (['common', 'organizations', 'consumers', '72f988bf-86f1-41af-91ab-2d7cd011db47', 'contoso.com', 'contoso.onmicrosoft.com', 'a-b.example.org'] as $ok) {
            $this->assertTrue(MicrosoftGraphClient::validDirectory($ok), $ok);
        }

        foreach (['', 'Common ', 'localhost', 'contoso', 'evil.com/../x', 'evil.com?x=1', 'a b.com', 'evil.com#', 'user@evil.com', '-bad.com', 'bad-.com', '72f988bf-86f1-41af-91ab-2d7cd011db4', str_repeat('a', 64).'.com', 'x.c', 'https://evil.com'] as $bad) {
            $this->assertFalse(MicrosoftGraphClient::validDirectory($bad), $bad);
        }
    }

    public function test_an_invalid_configured_directory_falls_back_to_organizations_in_urls(): void
    {
        $c = (new MicrosoftGraphClient())->withCredentials('id', 'secret-value', 'evil.com/../x');
        $this->assertSame('organizations', $c->directory());
        $this->assertStringStartsWith('https://login.microsoftonline.com/organizations/oauth2/v2.0/authorize?', $c->authUrl('outlook', 'st'));
    }

    public function test_ids_allow_graph_characters_and_nothing_else(): void
    {
        foreach (['contoso.sharepoint.com,11111111-aaaa,22222222-bbbb', 'b!AbC-d_e0=', 'AAMkAGI2=', 'root', '01ABCDEF$x', str_repeat('a', 256)] as $ok) {
            $this->assertSame($ok, MicrosoftGraphClient::safeId($ok));
        }

        foreach (['', 'a b', 'a/b', 'a\\b', 'a?b', 'a#b', 'a%2Fb', "a'b", 'a"b', 'a;b', "a\nb", 'a&b', 'a+b', 'ä', str_repeat('a', 257)] as $bad) {
            try {
                MicrosoftGraphClient::safeId($bad);
                $this->fail('accepted '.json_encode($bad));
            } catch (MicrosoftException $e) {
                $this->assertSame('bad_id', $e->errorCode);
                $this->assertSame(422, $e->httpStatus);
            }
        }
    }

    public function test_only_https_graph_links_are_accepted(): void
    {
        $this->assertSame('https://graph.microsoft.com/v1.0/x?a=1', MicrosoftGraphClient::assertGraphUrl('https://graph.microsoft.com/v1.0/x?a=1'));
        $this->assertSame('https://graph.microsoft.com:443/v1.0/x', MicrosoftGraphClient::assertGraphUrl('https://graph.microsoft.com:443/v1.0/x'));

        foreach (['http://graph.microsoft.com/x', 'https://graph.microsoft.com.evil.com/x', 'https://evil.com/graph.microsoft.com', 'https://evil.com/?h=graph.microsoft.com',
            'https://graph.microsoft.com@evil.com/x', 'https://u:p@graph.microsoft.com/x', 'https://graph.microsoft.com:444/x', '//graph.microsoft.com/x', 'graph.microsoft.com/x', '', 'javascript:alert(1)', 'file:///etc/passwd', 'https://GRAPH.microsoft.com.evil.com/'] as $bad) {
            try {
                MicrosoftGraphClient::assertGraphUrl($bad);
                $this->fail('accepted '.$bad);
            } catch (MicrosoftException $e) {
                $this->assertSame('bad_link', $e->errorCode);
            }
        }
    }

    public function test_only_known_services_have_scopes_and_none_can_write(): void
    {
        $this->assertSame('offline_access User.Read Sites.Read.All Files.Read.All', MicrosoftGraphClient::scopeFor('sharepoint'));
        $this->assertSame('offline_access User.Read Mail.Read Calendars.Read', MicrosoftGraphClient::scopeFor('outlook'));
        $this->expectException(MicrosoftException::class);
        MicrosoftGraphClient::scopeFor('teams');
    }

    public function test_parent_paths_are_decoded_and_the_root_is_empty(): void
    {
        $this->assertSame('/Docs/My Files', MicrosoftGraphClient::pathOf('/drives/b!X/root:/Docs/My%20Files'));
        $this->assertSame('', MicrosoftGraphClient::pathOf('/drives/b!X/root:'));
        $this->assertSame('/A', MicrosoftGraphClient::pathOf('/drive/root:/A/'));
        $this->assertNull(MicrosoftGraphClient::pathOf(null));
        $this->assertNull(MicrosoftGraphClient::pathOf('/no/marker'));
    }

    public function test_text_is_cleaned_and_bounded(): void
    {
        $this->assertSame("Title\nFee & policy", trim(preg_replace('/\s*\n\s*/', "\n", TextExcerpt::clip(TextExcerpt::fromHtml('<style>x{}</style><script>bad()</script><h1>Title</h1><p>Fee &amp; policy</p>'), 100))));
        $this->assertSame('abc', TextExcerpt::clip("\xEF\xBB\xBF  abc  ", 100), 'BOM and surrounding space removed');
        $this->assertSame('ab', TextExcerpt::clip('abcdef', 2));
        $this->assertSame('', TextExcerpt::clip('abc', 0));
        $this->assertSame('a b', TextExcerpt::clip("a \t  b", 100));
        $this->assertSame("a\n\nb", TextExcerpt::clip("a\r\n\r\n\r\n\r\nb", 100));
        $this->assertTrue(mb_check_encoding(TextExcerpt::clip("bad \xC3\x28 bytes", 100), 'UTF-8'), 'always valid UTF-8');
        $this->assertSame(3, mb_strlen(TextExcerpt::clip('äöüxyz', 3)), 'cut by characters, not bytes');
    }
}
