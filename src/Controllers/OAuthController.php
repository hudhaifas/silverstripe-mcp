<?php

namespace Hudhaifas\MCP\Controllers;

use Hudhaifas\MCP\Models\Connection;
use Hudhaifas\MCP\Security\OAuthClient;
use InvalidArgumentException;
use SilverStripe\CMS\Controllers\ModelAsController;
use SilverStripe\Control\Controller;
use SilverStripe\Control\Director;
use SilverStripe\Control\HTTPRequest;
use SilverStripe\Control\HTTPResponse;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\Model\ArrayData;
use SilverStripe\Model\List\ArrayList;
use SilverStripe\ORM\FieldType\DBDatetime;
use SilverStripe\Security\Security;
use SilverStripe\Security\SecurityToken;
use Throwable;

/**
 * Lets a member connect ChatGPT, Claude or another assistant to their account themselves: OAuth 2.1, by authorization
 * code with PKCE. Signing in is Silverstripe's own page, so every way to sign in that the site has works here, with
 * nothing to set up. Each is a Connection of the member's.
 *
 *   GET  /.well-known/oauth-protected-resource[/mcp]  where to ask for access to the MCP server (RFC 9728)
 *   GET  /.well-known/oauth-authorization-server      the addresses below (RFC 8414)
 *   GET  /.well-known/openai-apps-challenge           OpenAI's check that the domain is yours, to list a ChatGPT app
 *   GET  /oauth2/authorize                            sign in, then the page where the member agrees, and its POST
 *   POST /oauth2/token                                the tokens, for a code or a refresh token
 *   POST /oauth2/register                             an assistant introduces itself (RFC 7591)
 *   POST /oauth2/revoke                               an assistant gives up its tokens (RFC 7009)
 *   GET  /oauth2/connections                          the member's connected assistants, to disconnect them
 *
 * What the member agrees to is the site's: the levels it offers and its own choices in the configuration below, the
 * words in its language files, the look in its theme (templates/Hudhaifas/MCP/Controllers/Layout/OAuthController_*.ss).
 *
 * An extension may implement onAfterConnect($connection) and onAfterDisconnect($connection), to measure use.
 */
class OAuthController extends Controller
{
    private const ACCESS_SECONDS = 3600;
    private const CODE_SECONDS = 300;
    private const REUSE_SECONDS = 30;
    private const REQUEST = [
        'response_type',
        'client_id',
        'redirect_uri',
        'code_challenge',
        'code_challenge_method',
        'state',
        'scope',
        'resource',
    ];
    private const TOKEN_REQUEST = [
        'grant_type',
        'client_id',
        'resource',
        'code',
        'code_verifier',
        'redirect_uri',
        'refresh_token',
    ];

    /** @config Whether a member may let an assistant change data. The choice is theirs, and reading comes first */
    private static $allow_write = true;

    /**
     * @config
     * The site's own choices, each a Boolean column it adds to Connection, such as being measured or its cookies.
     * Unticked until the member ticks it, and theirs to change on the connections page. Its words are this class's
     * language keys under the column's name, and that name with _HELP
     */
    private static $consent_options = [];

    /** @config The address of the site's privacy policy or terms, shown where the member agrees */
    private static $policy_link = '';

    /** @config Where assistants are known to send the member back to. Any other is shown with a warning */
    private static $known_hosts = ['chatgpt.com', 'chat.openai.com', 'claude.ai', 'claude.com'];

    /** @config The token OpenAI gives when a ChatGPT app is submitted */
    private static $openai_challenge = '';

    private static $allowed_actions = [
        'protectedResource',
        'serverMetadata',
        'openaiChallenge',
        'authorize',
        'token',
        'register',
        'revoke',
        'connections',
    ];

    private static $url_handlers = [
        'oauth-protected-resource/$A' => 'protectedResource',
        'oauth-authorization-server' => 'serverMetadata',
        'openai-apps-challenge' => 'openaiChallenge',
    ];

    /** What a request without a valid token is told: where the member can sign in */
    public static function challenge(HTTPRequest $request): string
    {
        return 'Bearer realm="mcp", scope="read", resource_metadata="' . OAuthController::issuer()
            . '/.well-known/oauth-protected-resource/mcp"'
            . ($request->getHeader('Authorization') ? ', error="invalid_token"' : '');
    }

    private static function issuer(): string
    {
        return rtrim(Director::absoluteBaseURL(), '/');
    }

    //////// What an assistant reads first ////////

    public function protectedResource(): HTTPResponse
    {
        return $this->json(200, [
            'resource' => OAuthController::issuer() . '/mcp',
            'authorization_servers' => [OAuthController::issuer()],
            'scopes_supported' => OAuthController::scopes(),
            'bearer_methods_supported' => ['header'],
            'resource_name' => MCPController::config()->get('server_title'),
        ]);
    }

    public function serverMetadata(): HTTPResponse
    {
        $at = OAuthController::issuer() . '/oauth2/';

        return $this->json(200, [
            'issuer' => OAuthController::issuer(),
            'authorization_endpoint' => $at . 'authorize',
            'token_endpoint' => $at . 'token',
            'registration_endpoint' => $at . 'register',
            'revocation_endpoint' => $at . 'revoke',
            'scopes_supported' => OAuthController::scopes(),
            'response_types_supported' => ['code'],
            'grant_types_supported' => ['authorization_code', 'refresh_token'],
            'code_challenge_methods_supported' => ['S256'],
            'token_endpoint_auth_methods_supported' => ['none'],
            'revocation_endpoint_auth_methods_supported' => ['none'],
            'client_id_metadata_document_supported' => true,
            'authorization_response_iss_parameter_supported' => true,
        ]);
    }

    public function openaiChallenge(): HTTPResponse
    {
        $token = (string) static::config()->get('openai_challenge');

        return HTTPResponse::create($token, $token === '' ? 404 : 200)
            ->addHeader('Content-Type', 'text/plain; charset=utf-8');
    }

    //////// The member signs in and agrees ////////

    public function authorize(HTTPRequest $request): HTTPResponse
    {
        // First of all, so an address in client_id is fetched only for a member
        $member = Security::getCurrentUser();
        if (!$member) {
            return Security::permissionFailure(
                $this,
                _t(__CLASS__ . '.SIGN_IN', 'Sign in to connect the assistant to your account.')
            );
        }

        $asked = array_map(
            fn($value) => is_string($value) ? $value : '',
            array_intersect_key($request->requestVars(), array_flip(OAuthController::REQUEST))
        ) + array_fill_keys(OAuthController::REQUEST, '');
        try {
            $client = OAuthClient::find($asked['client_id']);
        } catch (InvalidArgumentException $e) {
            return $this->screen('error', ['Message' => $e->getMessage()], 400);
        }
        // Compared whole. Until it is one of the client's own the member is sent nowhere
        $redirect = $asked['redirect_uri'];
        if (!$client->allows($redirect)) {
            return $this->screen(
                'error',
                ['Message' => 'The redirect URI is not one the application registered.'],
                400
            );
        }

        $back = fn(array $answer) => $this->redirect($redirect . (str_contains($redirect, '?') ? '&' : '?')
            . http_build_query(
                $answer + array_filter(['state' => $asked['state']], 'strlen') + ['iss' => OAuthController::issuer()]
            ));
        if ($asked['response_type'] !== 'code') {
            return $back(['error' => 'unsupported_response_type']);
        }
        if ($asked['code_challenge_method'] !== 'S256' || !preg_match('/^[\w-]{43}$/', $asked['code_challenge'])) {
            return $back(['error' => 'invalid_request', 'error_description' => 'PKCE with S256 is required.']);
        }
        if (!$this->isOurs($asked['resource'])) {
            return $back(['error' => 'invalid_target']);
        }

        $levels = static::config()->get('allow_write') ? ['Read', 'Write'] : ['Read'];
        $options = static::config()->get('consent_options');
        if (!$request->isPOST()) {
            $host = (string) parse_url($redirect, PHP_URL_HOST);

            return $this->screen('consent', [
                'Title' => _t(__CLASS__ . '.CONSENT_TITLE', 'Connect {client} to {site}', [
                    'client' => $client->name,
                    'site' => MCPController::config()->get('server_title'),
                ]),
                'ClientName' => $client->name,
                'MemberName' => $member->getName(),
                'MemberID' => $member->ID,
                'Host' => $host,
                'IsKnownHost' => in_array($host, static::config()->get('known_hosts'), true),
                'Levels' => ArrayList::create(array_map(
                    fn($level) => ArrayData::create($this->words($level) + ['First' => $level === reset($levels)]),
                    $levels
                )),
                'Options' => ArrayList::create(array_map(
                    fn($name) => ArrayData::create($this->words($name)),
                    $options
                )),
                'PolicyLink' => static::config()->get('policy_link'),
                'Asked' => ArrayList::create(array_map(
                    fn($name) => ArrayData::create(['Name' => $name, 'Value' => $asked[$name]]),
                    OAuthController::REQUEST
                )),
            ]);
        }

        // Whoever read the page is who agrees, not another who signed in since in the same browser
        if (!SecurityToken::inst()->checkRequest($request) || (int) $request->postVar('member') !== $member->ID) {
            return $this->screen('error', ['Message' => _t(
                __CLASS__ . '.EXPIRED',
                'This page has expired. Go back to the assistant and connect again.'
            )], 400);
        }
        if ($request->postVar('decision') !== 'allow') {
            return $back(['error' => 'access_denied']);
        }

        $code = OAuthClient::encode(random_bytes(32));
        $ticked = array_map(fn($name) => $request->postVar($name) === '1', array_combine($options, $options));
        $level = $request->postVar('access');
        Connection::create($ticked + [
            'Title' => $client->name,
            'OwnerID' => $member->ID,
            // Until the code is exchanged
            'IsActive' => false,
            // The member's choice, whatever the assistant asked for
            'Access' => in_array($level, $levels, true) ? $level : reset($levels),
            'ClientID' => $asked['client_id'],
            'RedirectURI' => $redirect,
            'CodeHash' => Connection::hash($code),
            'CodeChallenge' => $asked['code_challenge'],
            'CodeExpires' => OAuthController::in(OAuthController::CODE_SECONDS),
        ])->write();

        return $back(['code' => $code]);
    }

    //////// The assistant's tokens ////////

    public function token(HTTPRequest $request): HTTPResponse
    {
        $asked = array_filter($request->postVars(), 'is_string')
            + array_fill_keys(OAuthController::TOKEN_REQUEST, '');
        if (!$this->isOurs($asked['resource'])) {
            return $this->refuse('invalid_target', 'This server gives tokens for its MCP server only.');
        }

        if ($asked['grant_type'] === 'authorization_code') {
            $code = ['CodeHash' => Connection::hash($asked['code'])];
            $spent = ['CodeHash' => null];
            $connection = Connection::get()->filter($code)->first();
            $good = $connection
                && $connection->CodeExpires > OAuthController::in(0)
                && $connection->ClientID === $asked['client_id']
                && $connection->RedirectURI === $asked['redirect_uri']
                && $connection->activeOwner()
                && preg_match('/^[\w.~-]{43,128}$/D', $asked['code_verifier'])
                && hash_equals(
                    $connection->CodeChallenge,
                    OAuthClient::encode(hash('sha256', $asked['code_verifier'], true))
                );
            if (!$good) {
                // A wrong try spends it
                $connection?->swap($spent, $code);

                return $this->refuse('invalid_grant', 'The code is invalid, expired or already used.');
            }

            $response = $this->issue($connection, $spent + ['IsActive' => 1], $code);
            if ($response->getStatusCode() === 200) {
                $this->tell('onAfterConnect', $connection);
            }

            return $response;
        }

        if ($asked['grant_type'] === 'refresh_token') {
            $current = ['RefreshHash' => Connection::hash($asked['refresh_token']), 'IsActive' => 1];
            $connection = Connection::get()->filter($current)->first();
            $family = strstr($asked['refresh_token'], '.', true) ?: '';
            $good = $connection && $connection->ClientID === $asked['client_id'] && $connection->activeOwner();
            $response = $good ? $this->issue($connection, [], $current, $family) : null;
            if ($response?->getStatusCode() === 200) {
                return $response;
            }
            if ((!$connection || $good) && $used = Connection::get()->find('FamilyHash', Connection::hash($family))) {
                // Used before: two have it, and which is the assistant can't be told, so it ends (RFC 9700, 4.14.2).
                // But an assistant may ask twice at once: the second, with the token used a moment ago, is only refused
                $rotated = strtotime((string) $used->AccessExpires) - OAuthController::ACCESS_SECONDS;
                $isTwin = $used->PreviousHash === $current['RefreshHash']
                    && $used->ClientID === $asked['client_id']
                    && $rotated + OAuthController::REUSE_SECONDS >= DBDatetime::now()->getTimestamp();
                if (!$isTwin) {
                    $this->disconnect($used);
                }
            }

            return $this->refuse('invalid_grant', 'The refresh token is invalid or was revoked.');
        }

        return $this->refuse('unsupported_grant_type', 'Use authorization_code or refresh_token.');
    }

    /** New tokens in the place of the old, if what was given for them hasn't been used meanwhile */
    private function issue(Connection $connection, array $set, array $where, string $family = ''): HTTPResponse
    {
        $access = OAuthClient::encode(random_bytes(32));
        $family = $family ?: OAuthClient::encode(random_bytes(32));
        $refresh = $family . '.' . OAuthClient::encode(random_bytes(32));
        $issued = $connection->swap($set + [
            'AccessHash' => Connection::hash($access),
            'RefreshHash' => Connection::hash($refresh),
            'PreviousHash' => $where['RefreshHash'] ?? null,
            'FamilyHash' => Connection::hash($family),
            'AccessExpires' => OAuthController::in(OAuthController::ACCESS_SECONDS),
        ], $where);

        return $issued ? $this->json(200, [
            'access_token' => $access,
            'token_type' => 'Bearer',
            'expires_in' => OAuthController::ACCESS_SECONDS,
            'refresh_token' => $refresh,
            'scope' => $connection->Access === 'Write' ? 'read write' : 'read',
        ]) : $this->refuse('invalid_grant', 'It was already used.');
    }

    public function register(HTTPRequest $request): HTTPResponse
    {
        try {
            return $this->json(201, OAuthClient::register((array) json_decode((string) $request->getBody(), true)));
        } catch (InvalidArgumentException $e) {
            return $this->refuse('invalid_client_metadata', $e->getMessage());
        }
    }

    /** The same answer whether or not it knew the token */
    public function revoke(HTTPRequest $request): HTTPResponse
    {
        $hash = Connection::hash((string) $request->postVar('token'));
        $connection = Connection::get()->filterAny(['RefreshHash' => $hash, 'AccessHash' => $hash])->first();
        if ($connection) {
            $this->disconnect($connection);
        }

        return $this->json(200, []);
    }

    //////// The member's connections ////////

    public function connections(HTTPRequest $request): HTTPResponse
    {
        $member = Security::getCurrentUser();
        if (!$member) {
            return Security::permissionFailure($this);
        }
        $connections = Connection::get()->filter(['OwnerID' => $member->ID, 'IsActive' => true]);
        $options = static::config()->get('consent_options');

        if ($request->isPOST()) {
            if (!SecurityToken::inst()->checkRequest($request)) {
                return $this->httpError(400);
            }
            $connection = $connections->byID((int) $request->postVar('ID'));
            $option = $request->postVar('option');
            if ($connection && $option === null) {
                $this->disconnect($connection);
            } elseif ($connection && in_array($option, $options, true)) {
                $connection->swap([$option => $request->postVar('value') === '1' ? 1 : 0]);
            }

            return $this->redirect(Director::baseURL() . 'oauth2/connections');
        }

        return $this->screen('connections', [
            'Connections' => ArrayList::create(array_map(fn($connection) => ArrayData::create([
                'Connection' => $connection,
                'Level' => $this->words($connection->Access)['Label'],
                'Options' => ArrayList::create(array_map(
                    fn($name) => ArrayData::create($this->words($name) + ['On' => (bool) $connection->$name]),
                    $options
                )),
            ]), $connections->toArray())),
        ]);
    }

    /** At once, and for good. Its tokens go with it, so a refresh at the same moment brings nothing back */
    private function disconnect(Connection $connection): void
    {
        if ($connection->swap(['IsActive' => 0, 'AccessHash' => null, 'RefreshHash' => null], ['IsActive' => 1])) {
            $this->tell('onAfterDisconnect', $connection);
        }
    }

    /** It is done and can't be told again, so an extension that fails doesn't fail the answer */
    private function tell(string $hook, Connection $connection): void
    {
        try {
            $this->extend($hook, $connection);
        } catch (Throwable $e) {
            MCPController::log($e);
        }
    }

    //////// Helpers ////////

    /** RFC 8707: the resource a client names, if it does, is this site's MCP server */
    private function isOurs(string $resource): bool
    {
        return in_array(rtrim($resource, '/'), ['', OAuthController::issuer() . '/mcp'], true);
    }

    private static function scopes(): array
    {
        return static::config()->get('allow_write') ? ['read', 'write'] : ['read'];
    }

    private static function in(int $seconds): string
    {
        return date('Y-m-d H:i:s', DBDatetime::now()->getTimestamp() + $seconds);
    }

    /** A level or a choice, in the site's words */
    private function words(string $name): array
    {
        return [
            'Name' => $name,
            'Label' => _t(__CLASS__ . ".$name", $name),
            // A space, as Silverstripe warns of an empty default
            'Help' => _t(__CLASS__ . ".{$name}_HELP", ' '),
        ];
    }

    /** A page inside the site's own, as Silverstripe does its sign in page */
    private function screen(string $name, array $data, int $status = 200): HTTPResponse
    {
        $data += [
            'Title' => _t(__CLASS__ . '.TITLE', 'Connected assistants'),
            'SecurityID' => SecurityToken::inst()->getValue(),
            'ConnectionsLink' => Director::baseURL() . 'oauth2/connections',
            'AuthorizeLink' => Director::baseURL() . 'oauth2/authorize',
        ];
        $layout = __CLASS__ . "_$name";
        // For a theme with no $Layout, as when there is none
        $data['Content'] = ArrayData::create($data)->renderWith(['type' => 'Layout', $layout]);
        $page = $this->holder()
            ->customise($data)
            ->renderWith([$layout, ...Security::singleton()->getTemplatesFor($name)]);

        return HTTPResponse::create($page, $status)
            ->addHeader('Cache-Control', 'no-store')
            // No other site may put it in a frame, to have it clicked unseen
            ->addHeader('X-Frame-Options', 'DENY')
            ->addHeader('Content-Security-Policy', "frame-ancestors 'none'");
    }

    /** The site's own page around ours, when it has one, made as Security::getResponseController() does it */
    private function holder(): Controller
    {
        $class = (string) Security::config()->get('page_class');
        if (!class_exists($class)) {
            return $this;
        }
        $page = Injector::inst()->create($class);
        $page->URLSegment = 'oauth2';
        // One of its own, so a theme that caches by ID never shows a member the page of another
        $page->ID = -1 * random_int(1, 10000000);
        $holder = ModelAsController::controller_for($page);
        $holder->setRequest($this->getRequest());
        $holder->doInit();

        return $holder;
    }

    private function refuse(string $error, string $description): HTTPResponse
    {
        return $this->json(400, ['error' => $error, 'error_description' => $description]);
    }

    private function json(int $status, array $body): HTTPResponse
    {
        return HTTPResponse::create(json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), $status)
            ->addHeader('Content-Type', 'application/json')
            ->addHeader('Cache-Control', 'no-store');
    }
}
