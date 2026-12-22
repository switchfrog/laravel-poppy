<?php

declare(strict_types=1);

namespace Switchfrog\Poppy\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Switchfrog\Poppy\Discovery;

final class DiscoveryTest extends TestCase
{
    private const COMPANY = ['organization' => ['name' => 'Shop', 'domain' => 'shop.test']];

    private const ISSUER = 'https://auth.shop.test/tenant';

    public function test_full_document_and_protected_resource_are_distinct(): void
    {
        $scope = 'poppy:browser-sign-in';
        $auth = [
            'issuer' => self::ISSUER,
            'scopes' => [$scope => 'Full access to your account'],
            'scope_hints' => [$scope => ['changes' => 'irreversible', 'personal_data' => true]],
        ];
        $public = [
            'web' => ['browser_session_endpoint' => 'https://shop.test/join', 'unscoped' => true],
            'apis' => [['type' => 'mcp', 'url' => 'https://shop.test/mcp', 'description' => 'Find items']],
            'agent' => ['protocols' => [[
                'type' => 'poppy', 'endpoint' => 'https://shop.test/chat',
                'access' => 'signed_in', 'description' => 'Order help',
            ]]],
            'tasks' => ['endpoint' => 'https://shop.test/tasks'],
            'extensions' => [
                'browser-control' => [['version' => '1']],
                'operations' => [['version' => '3', 'endpoint' => 'https://shop.test/operations']],
                'shop.test/gift-wrap' => [['version' => '1', 'colors' => ['red']]],
                'mediated-sign-in' => [[
                    'version' => '1', 'scopes' => [$scope],
                    'fields' => [['name' => 'email', 'label' => 'Email', 'secret' => false]],
                ]],
            ],
            'supported_versions' => ['0.9' => 'https://shop.test/previous.json'],
        ];
        $discovery = Discovery::fromConfig(self::COMPANY + $public + ['oauth' => $auth + ['scopes_supported' => [$scope]]]);
        self::assertEquals(
            self::COMPANY + ['protocol_version' => '1.0', 'auth' => $auth] + $public,
            json_decode(json_encode($discovery->document('SHOP.TEST:443', false), JSON_THROW_ON_ERROR), true)
        );
        self::assertSame([
            'resource' => 'https://shop.test', 'authorization_servers' => [self::ISSUER], 'scopes_supported' => [$scope],
        ], $discovery->document('shop.test', true));
    }

    public function test_agent_can_be_the_only_channel_and_disabled_sign_in_keeps_identity(): void
    {
        $discovery = Discovery::fromConfig(self::COMPANY + [
            'web' => ['disabled' => true],
            'extensions' => ['operations' => [['version' => '3']]],
            'agent' => ['protocols' => [[
                'type' => 'poppy', 'endpoint' => 'https://shop.test/chat', 'description' => 'Ask for help',
            ]]],
            'oauth' => ['issuer' => self::ISSUER, 'disabled' => true, 'scopes_supported' => []],
        ]);
        self::assertTrue($discovery->document('shop.test', false)['auth']['disabled'] ?? null);
        self::assertSame([
            'resource' => 'https://shop.test', 'authorization_servers' => [self::ISSUER],
        ], $discovery->document('shop.test', true));
    }

    public function test_default_port_cannot_be_appended_to_an_allowed_port(): void
    {
        $discovery = Discovery::fromConfig(self::COMPANY + ['hosts' => ['shop.test:8443']]);
        self::assertNotNull($discovery->document('shop.test:8443', false));
        self::assertNull($discovery->document('shop.test:8443:443', false));
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function invalid(): iterable
    {
        foreach (['999.999.999.999', '0177.0.0.1', '0.0.0.0', '0x7f.0.0.1', '127.1', 'shop.test:8443:443', 'shop.test.'] as $host) {
            yield $host => [['hosts' => [$host]]];
        }
        foreach (['https://auth.test:443', 'https://auth.test?', 'https://user@auth.test', 'https://auth.test/%zz'] as $url) {
            yield $url => [['oauth' => ['issuer' => $url]]];
        }
        yield 'empty hosts' => [['hosts' => []]];
        yield 'no channels' => [['web' => ['disabled' => true]]];
        yield 'unscoped without join' => [['web' => ['unscoped' => true]]];
        yield 'join with query' => [['web' => ['browser_session_endpoint' => 'https://shop.test/join?x']]];
        yield 'MCP fragment' => [['apis' => [['type' => 'mcp', 'url' => 'https://shop.test/mcp#x', 'description' => 'Help']]]];
        yield 'unknown key' => [['oauth' => ['issuer' => self::ISSUER, 'client_secret' => 'private']]];
        yield 'invalid hints' => [['oauth' => ['issuer' => self::ISSUER, 'scope_hints' => ['read' => ['personal_data' => true]]]]];
        yield 'foreign document' => [['supported_versions' => ['0.9' => 'https://other.test/old']]];
        yield 'reserved extension' => [['extensions' => ['custom' => [['version' => '1']]]]];
        yield 'null endpoint' => [['extensions' => ['operations' => [['version' => '3', 'endpoint' => null]]]]];
        yield 'browser control without join' => [['extensions' => ['browser-control' => [['version' => '1']]]]];
        yield 'website operations without join' => [['extensions' => ['operations' => [[
            'version' => '3', 'endpoint' => 'https://shop.test/operations',
        ]]]]];
        yield 'mediated sign-in without issuer' => [['extensions' => ['mediated-sign-in' => [['version' => '2']]]]];
        yield 'signed in without issuer' => [['agent' => ['protocols' => [[
            'type' => 'poppy', 'endpoint' => 'https://shop.test/chat', 'access' => 'signed_in', 'description' => 'Help',
        ]]]]];
    }

    /** @param array<string, mixed> $options */
    #[DataProvider('invalid')]
    public function test_invalid_config_is_rejected(array $options): void
    {
        $this->expectException(InvalidArgumentException::class);
        Discovery::fromConfig(self::COMPANY + $options);
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function badFields(): iterable
    {
        $auth = ['issuer' => self::ISSUER];
        $agent = ['type' => 'poppy', 'endpoint' => 'https://shop.test/chat', 'description' => 'Chat'];
        $pin = ['name' => 'pin', 'label' => 'PIN', 'secret' => true];
        $mediated = ['version' => '1', 'fields' => [$pin], 'scopes' => ['read']];
        foreach ([
            'padded version' => [['version' => '1 '], 'extensions[0].version'],
            'duplicate field' => [['fields' => [$pin, $pin]], 'mediated-sign-in.fields[1].name'],
            'reserved name' => [['fields' => [['name' => 'client_secret'] + $pin]], 'mediated-sign-in.fields[0].name'],
            'padded name' => [['fields' => [['name' => ' scope '] + $pin]], 'mediated-sign-in.fields[0].name'],
            'nonboolean secret' => [['fields' => [['secret' => 'yes'] + $pin]], 'mediated-sign-in.fields[0].secret'],
            'empty scopes' => [['scopes' => []], 'mediated-sign-in.scopes'],
            'invalid scope' => [['scopes' => ['two words']], 'mediated-sign-in.scopes[0]'],
        ] as $case => [$override, $field]) {
            yield $case => [['oauth' => $auth, 'extensions' => ['mediated-sign-in' => [$override + $mediated]]], $field];
        }
        yield 'padded protocol' => [['agent' => ['protocols' => [['type' => 'poppy '] + $agent]]], 'agent.protocols[0].type'];
        yield 'disabled sign-in' => [['oauth' => $auth + ['disabled' => true], 'agent' => ['protocols' => [
            $agent + ['access' => 'signed_in'],
        ]]], 'agent.protocols[0].access'];
        yield 'scope list' => [['oauth' => $auth + ['scopes' => ['orders:read']]], 'oauth.scopes'];
        yield 'hint list' => [['oauth' => $auth + ['scope_hints' => [['changes' => 'none', 'personal_data' => false]]]], 'oauth.scope_hints'];
        yield 'no description' => [['apis' => [['type' => 'mcp', 'url' => 'https://shop.test/mcp']]], 'apis[0].description'];
        yield 'bad host index' => [['hosts' => ['shop.test', 'bad']], 'hosts[1]'];
        yield 'invalid URL character' => [['oauth' => ['issuer' => 'https://shop.test/<bad>']], 'oauth.issuer'];
        yield 'tasks' => [['tasks' => ['endpoint' => 'http://shop.test/tasks']], 'tasks.endpoint'];
        yield 'current document' => [['supported_versions' => ['0.9' => 'https://shop.test/.well-known/poppy.json']], 'supported_versions.0.9'];
        yield 'non-JSON number' => [['extensions' => ['shop.test/test' => [['version' => '1', 'data' => INF]]]], 'discovery JSON'];
        yield 'invalid UTF-8' => [['extensions' => ['shop.test/test' => [['version' => '1', 'data' => "\xff"]]]], 'discovery JSON'];
        yield 'object' => [['extensions' => ['shop.test/test' => [['version' => '1', 'data' => new \stdClass]]]], 'extensions JSON value'];
    }

    /** @param array<string, mixed> $input */
    #[DataProvider('badFields')]
    public function test_invalid_field_is_identified_without_including_values(array $input, string $path): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid Poppy '.$path);
        Discovery::fromConfig(self::COMPANY + $input);
    }
}
