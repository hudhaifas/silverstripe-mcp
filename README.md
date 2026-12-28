# Silverstripe MCP

_An MCP server for your SilverStripe site: ChatGPT, Claude and other assistants call the tools you give them._

The module has the endpoint, the protocol, the sign in and the access levels, and knows nothing of what your site is about. You
write the tools, and a few lines of configuration.

* An MCP server ([Model Context Protocol](https://modelcontextprotocol.io), Streamable HTTP) on the official PHP SDK, `mcp/sdk`
* An interface of two methods for tools, with their arguments checked before they run
* Levels: read only, changes data, administrators only
* Members connect Claude or ChatGPT to their own account themselves (OAuth), signing in as they do on your site
* No keys to make or copy: an assistant only ever acts as the member who connected it

> ✅ Requires SilverStripe 6 and PHP 8.3

---

## 📦 Installation

```bash
composer require hudhaifas/silverstripe-mcp
```

Composer asks whether to trust the plugin of `php-http/discovery`, which the SDK needs as a library only: answer no, or put
`"php-http/discovery": false` under `config.allow-plugins`.

Then build the database:

```bash
vendor/bin/sake db:build --flush
```

That is all: `/mcp` answers, members can sign in and connect an assistant, and `/oauth2/connections` lists what they connected.
What is left for your site is its tools, and its name.

The module's configuration is named `silverstripe-mcp`. A module or site that changes it loads after it:

```yaml
---
Name: my-mcp
After: '#silverstripe-mcp'
---
Hudhaifas\MCP\Controllers\MCPController:
  server_title: 'Stamp collectors'
Hudhaifas\MCP\ToolRegistry:
  tools:
    GetStamp: GetStampTool
```

On Apache, check that `/.well-known/oauth-protected-resource` answers. Some hosts refuse every address that starts with a dot
before Silverstripe sees it, and assistants look for the sign in there.

---

## 🔗 Connecting an assistant

Your server needs no listing in a directory and no review: a member gives the assistant its address, `https://your-site.com/mcp`,
and signs in to your site when asked. There is no client ID, secret or key to fill in.

| | |
| --- | --- |
| **Claude** (web, desktop, mobile) | *Customize → Connectors → + Add → Add custom connector*, then the address. On Team and Enterprise an owner adds it first, in *Organization settings → Connectors*. [Claude's help](https://support.claude.com/en/articles/11175166-getting-started-with-custom-connectors) |
| **Claude Code** | `claude mcp add --transport http my-site https://your-site.com/mcp`, then `/mcp` to sign in |
| **ChatGPT** (web) | *Plugins → + → Add custom MCP server*, the address, and OAuth. It may need developer mode, or a workspace's administrator to allow it. [OpenAI's guide](https://developers.openai.com/api/docs/guides/developer-mode) |
| **Another client** | The address, with Streamable HTTP and OAuth. It is sent back to an `https` address, or to `http` on `localhost` |

Claude and ChatGPT connect from their own servers, so the site must be on the public internet, with `https` on its usual port and
no redirect to another host (from `your-site.com` to `www`, say: give the final address). A firewall must let them reach `/mcp`,
`/oauth2` and `/.well-known`.

To list it in their directories later, the same server serves: OpenAI's check of your domain is
`Hudhaifas\MCP\Controllers\OAuthController.openai_challenge`.

---

## 🧩 Writing a tool

Implement `Hudhaifas\MCP\Tool`, whose comments list everything `describe()` may say:

```php
use Hudhaifas\MCP\Tool;
use Hudhaifas\MCP\ToolException;

class GetStampTool implements Tool
{
    public static function describe(): array
    {
        return [
            'readOnly' => true,
            'description' => 'One stamp of the collection, with its year and country.',
            'parameters' => [
                'ID' => ['type' => 'integer', 'required' => true, 'minimum' => 1],
            ],
        ];
    }

    public static function run(array $params): array
    {
        $stamp = Stamp::get()->byID($params['ID']);
        if (!$stamp || !$stamp->canView()) {
            throw new ToolException('No such stamp, or you may not see it.');
        }

        return ['ID' => $stamp->ID, 'Title' => $stamp->Title, 'Year' => $stamp->Year];
    }
}
```

Register it, in the module or site the tool belongs to:

```yaml
Hudhaifas\MCP\ToolRegistry:
  tools:
    GetStamp: GetStampTool
```

### Who may do what

Access is checked in two places:

1. **The server, by the tool's level and the connection.** A tool it may not have is neither listed nor run:

   | The tool says | Who has it |
   | --- | --- |
   | `'readOnly' => true` | any connection |
   | anything else, or nothing | one whose member let it edit |
   | `'admin' => true` | as above, and only when the member is an administrator |

   A read only connection never changes data, not even an administrator's. A site can keep more tools for administrators with
   `ToolRegistry.admin_only`, a list of names.
2. **The tool, for the record it was asked for**, with `canView()` and `canEdit()`.

The server also checks the arguments against `parameters`, the same JSON Schema the assistant is given, before
`run()`, so a tool doesn't check them again. An object takes only the properties it names, in objects and lists inside
it too, unless it says `'additionalProperties' => true`. What you write under `oneOf`, `anyOf`, `allOf` or
`additionalProperties` is sent as it is, so say it there yourself.

The person is told the text of a `ToolException` or a validation error; any other failure is only "The tool failed."

### Members who connect their own assistant

Signing in is Silverstripe's own page (`Security/login`), so whatever your site has there works: email and password, Google,
Facebook, or one you add later. There is nothing to set up for it here. Signing in with another site needs
`SilverStripe\Control\Session.cookie_samesite: Lax`, as it does without this module.

The assistant then acts as that member, with their rights, and the member disconnects it at `/oauth2/connections`. What they
agree to is yours to say:

```yaml
Hudhaifas\MCP\Controllers\OAuthController:
  allow_write: true                   # false: a member may only let an assistant read
  policy_link: '/privacy'
  consent_options: ['MayMeasure']     # your own choices: tracking, cookies, anything
Hudhaifas\MCP\Models\Connection:
  write_limit: 500                    # the changes a connection may make in an hour
  admin_write_limit: 1500
```

* **The hourly limit** counts calls of tools that change data. A tool that changes a record for each item of a list says so with
  `'counts' => 'Items'` in `describe()`, the name of that argument, and each item is counted. The module can't know of other
  records a call changes.
* **A choice of your own** is a Boolean column you add to `Connection` with an extension. It is a box the member ticks, never
  ticked for them, and can take back at `/oauth2/connections`. The module only keeps the answer: your code reads it, from
  `Grant::current()->connection->MayMeasure`, before it does what it asked about.
* **The words** are in the language files, for you to replace: `Write_HELP` says what editing means on your site, and
  `MayMeasure` and `MayMeasure_HELP` are your own choice's, all under `Hudhaifas\MCP\Controllers\OAuthController`.
* **The look** is your theme's, inside the template of your sign in page. Its styles are one file for you to replace, in your
  theme: `templates/Hudhaifas/MCP/Controllers/Includes/OAuthStyle.ss`.

An extension of `OAuthController` may implement `onAfterConnect($connection)` and `onAfterDisconnect($connection)`.

---

## 🔌 The MCP server

`/mcp` is for assistants' servers and programs: a request from a page in a browser is
refused.

```yaml
Hudhaifas\MCP\Controllers\MCPController:
  server_name: 'stamps'
  server_title: 'Stamp collectors'
  instructions: 'A catalogue of stamps. Titles are in the language of the country.'
  server_icons:
    - { src: 'themes/mine/images/icon.png', mimeType: 'image/png', sizes: ['512x512'] }
```

Claude doesn't see a new tool until a new conversation when it speaks protocol 2026-07-28
([its issue](https://github.com/anthropics/claude-code/issues/88172)). With `legacy_protocol_only: true` the server takes
only the versions before it, with which Claude reads the list on every connection. It also shuts out a client that speaks
nothing older.

A connection stops working when its member is deleted, and while Silverstripe wouldn't let them sign in: locked out after wrong
passwords, or refused by an extension's `canLogIn()`. Administrators see all the connections in the CMS, under **Connected
assistants**, and can delete one, which ends it for good.

An extension of `MCPController` may implement `onAfterMcpRequest()` to measure use. For a request that was refused,
`Connection::from($request)` is the connection whose token it carried.

### Try it

Run the official Inspector, give it your `/mcp` address with Streamable HTTP, and sign in when it asks:

```bash
npx @modelcontextprotocol/inspector
```

---

## 🧭 How it works

For the curious: nothing here is needed to write a tool.

A member connects an assistant once. After that, every call goes the same way:

```mermaid
sequenceDiagram
    actor Member
    participant Assistant
    participant OAuth as OAuthController
    participant MCP as MCPController
    participant Registry as ToolRegistry
    participant SDK as MCP SDK + RegisteredTool
    participant Tool as Your tool

    Note over Member,OAuth: Once: connecting
    Assistant->>OAuth: may I connect?
    OAuth->>Member: sign in, then choose what it may do
    Member->>OAuth: read only, or read and edit
    OAuth-->>Assistant: a code, by redirect
    Assistant->>OAuth: the code and its PKCE verifier
    OAuth-->>Assistant: access and refresh tokens

    Note over Assistant,Tool: Every call
    Assistant->>MCP: call GetStamp, with the access token
    MCP->>MCP: Grant::from(request): which member, what access?
    MCP->>Registry: toolsFor(grant)
    Registry->>Tool: describe()
    Registry-->>MCP: only the tools they may have
    MCP->>SDK: the call, as the member
    SDK->>SDK: check the arguments, count a change
    SDK->>Tool: run(arguments)
    Tool-->>SDK: the answer, or a ToolException
    SDK-->>MCP: the answer
    MCP-->>Assistant: the answer
```

A call without a valid token is answered 401 with the address to sign in at, and a tool that isn't in the member's list is
refused as if it didn't exist.

The classes behind it. The only one you write is the tool:

```mermaid
classDiagram
    direction TB
    class MCPController {
        +index(request)
    }
    class OAuthController {
        +authorize()
        +token()
        +connections()
    }
    class ToolRegistry {
        tools
        admin_only
        +toolsFor(grant)$
    }
    class RegisteredTool {
        +definition
        +execute(arguments)
    }
    class Tool {
        <<interface>>
        +describe()$ array
        +run(params)$
    }
    class Grant {
        +member
        +connection
        +from(request)$
        +allows(tool) bool
        +act(callback)
    }
    class Connection {
        Access: Read or Write
        IsActive
        Owner: Member
    }
    MCPController ..> Grant : who asks?
    MCPController ..> ToolRegistry : which tools?
    ToolRegistry ..> Grant : allows it?
    ToolRegistry ..> RegisteredTool : creates
    ToolRegistry ..> Tool : describe
    RegisteredTool ..> Tool : run
    Tool <|.. GetStampTool : yours
    Grant o-- Connection
    OAuthController ..> Connection : creates, ends
```

---

## 📜 License

[MIT](LICENSE)

---

## ✍️ Maintainer

Hudhaifa – [amlineage.com](https://amlineage.com)
