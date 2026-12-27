# Silverstripe MCP

_An MCP server for your SilverStripe site: ChatGPT, Claude and other assistants call the tools you give them._

The module has the endpoint, the protocol, the sign in and the access levels, and knows nothing of what your site is about. You
write the tools, and a few lines of configuration.

* An MCP server ([Model Context Protocol](https://modelcontextprotocol.io), Streamable HTTP) on the official PHP SDK, `mcp/sdk`
* A base class for tools, with their arguments checked before they run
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

Turn it on with its routes, in your site's `_config`:

```yaml
---
Name: my-mcp
After: '*'
---
SilverStripe\Control\Director:
  rules:
    'mcp//$Action': 'Hudhaifas\MCP\Controller\MCPController'
    'oauth2//$Action': 'Hudhaifas\MCP\Controller\OAuthController'
    '.well-known//$Action/$A': 'Hudhaifas\MCP\Controller\OAuthController'
```

Then build the database:

```bash
vendor/bin/sake db:build --flush
```

---

## 🧩 Writing a tool

Extend `Hudhaifas\MCP\Tool`, whose comments list everything `describe()` may say:

```php
use Hudhaifas\MCP\Tool;
use Hudhaifas\MCP\ToolException;

class GetStampTool extends Tool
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

    public static function run(array $params)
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
`run()`. The person is told the text of a `ToolException` or a validation error; any other failure is only
"The tool failed."

### Members who connect their own assistant

A member adds your `/mcp` address in Claude or ChatGPT, signs in, and agrees.

Signing in is Silverstripe's own page (`Security/login`), so whatever your site has there works: email and password, Google,
Facebook, or one you add later. There is nothing to set up for it here. Signing in with another site needs
`SilverStripe\Control\Session.cookie_samesite: Lax`, as it does without this module.

The assistant then acts as that member, with their rights, and the member disconnects it at `/oauth2/connections`. What they
agree to is yours to say:

```yaml
Hudhaifas\MCP\Controller\OAuthController:
  allow_write: true                   # false: a member may only let an assistant read
  policy_link: '/privacy'
  consent_options: ['MayMeasure']     # your own choices: tracking, cookies, anything
Hudhaifas\MCP\Model\Connection:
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
  `MayMeasure` and `MayMeasure_HELP` are your own choice's, all under `Hudhaifas\MCP\Controller\OAuthController`.
* **The look** is your theme's, inside the template of your sign in page. To change the page itself, copy
  `templates/Hudhaifas/MCP/Controller/Layout/OAuthController_consent.ss` to your theme.

An extension of `OAuthController` may implement `onAfterLink($connection)` and `onAfterUnlink($connection)`.

---

## 🔌 The MCP server

The address to give the assistant is `/mcp`. It is for assistants' servers and programs: a request from a page in a browser is
refused.

```yaml
Hudhaifas\MCP\Controller\MCPController:
  server_name: 'stamps'
  server_title: 'Stamp collectors'
  instructions: 'A catalogue of stamps. Titles are in the language of the country.'
  server_icons:
    - { src: 'themes/mine/images/icon.png', mimeType: 'image/png', sizes: ['512x512'] }
```

A connection stops working when its member is deleted, and while Silverstripe wouldn't let them sign in: locked out after wrong
passwords, or refused by an extension's `canLogIn()`. Administrators see all the connections in the CMS, under **Connected
assistants**, and can turn one off.

An extension of `MCPController` may implement `onAfterMcpRequest()` to measure use.

### Try it

Run the official Inspector, give it your `/mcp` address with Streamable HTTP, and sign in when it asks:

```bash
npx @modelcontextprotocol/inspector
```

---

## 📜 License

MIT

---

## ✍️ Maintainer

Hudhaifa – [amlineage.com](https://amlineage.com)
