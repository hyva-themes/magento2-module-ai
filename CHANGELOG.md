# Changelog
All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.0.0/).

## [1.3.2] - 2026-12-11

[1.3.2]: https://gitlab.hyva.io/hyva-themes/ai/module-ai/-/compare/1.3.1...1.3.2

### Security
- The generic AI endpoint `hyva_ai/ai/process` needs its own resource, AI Requests (`Hyva_Ai::process`) under Content, instead of any Content permission. Before, any admin role with a Content permission, for example only Content > Elements > Blocks, could run every registered handler, such as the CMS AI translations, with the merchant's AI provider account (GHSA-qj26-p332-j243). Restricted roles that use features calling this endpoint may need to be granted the resource after the upgrade (see the data patch below), in System > Permissions > User Roles.  
  Thanks to [Scott Robinson](https://github.com/ssx) for the report!  
  Advisory: [GHSA-qj26-p332-j243](https://github.com/hyva-themes/magento2-module-ai/security/advisories/GHSA-qj26-p332-j243)
- A data patch adds rules for AI Requests (`Hyva_Ai::process`) and the Hyvä AI Section (`Hyva_Ai::config`, added in 1.3.1) to existing roles that have no rule for them. Before Magento 2.4.8, such roles could otherwise inherit the permission of the parent resource (Content or Stores > Settings > Configuration). For AI Requests, roles that allow Content and deny nothing below it are allowed the resource, as if it had been there when the role was saved; all other roles are denied it. The Hyvä AI Section, which holds the provider API keys, is denied to all of these roles, as 1.3.1 intended. On Magento before 2.4.8, roles that manage the AI settings through an inherited permission need to be granted Hyvä AI Section after the upgrade, in System > Permissions > User Roles. Roles with Resource Access "All" are not changed.
- Handlers can register their feature's ACL resource in the new `handlerAclResources` argument of the endpoint, which then checks it too and answers with HTTP 403 and a JSON error message if the role lacks it.
- The endpoint no longer accepts GET requests, which could be forged cross-site when Add Secret Key to URLs is disabled. The handler data is only read from the `data` POST field, not from the query string, has to be a JSON object or array, and is limited to 512 KB by default (new `maxDataSize` argument). The controller no longer implements `HttpGetActionInterface` and `CsrfAwareActionInterface`; the CSRF opt-out had no effect, since admin POST requests always need a valid form key.

## [1.3.1] - 2026-10-13

[1.3.1]: https://gitlab.hyva.io/hyva-themes/ai/module-ai/-/compare/1.3.0...1.3.1

### Changed
- The Hyvä AI settings section (Stores > Configuration > Hyvä AI > Settings), which holds the provider API keys, needs its own resource, Hyvä AI Section (`Hyva_Ai::config`) under Stores > Settings > Configuration, instead of Content. The provider connection test needs it too. Existing roles are not migrated; grant it to roles that manage AI settings.

## [1.3.0] - 2026-10-09

[1.3.0]: https://gitlab.hyva.io/hyva-themes/ai/module-ai/-/compare/1.2.0...1.3.0

### Added
- A **Run requests using** setting that chooses how features run AI requests by default, for example direct PHP or a worker such as Hyvä AI Worker. Each feature can override it. When it isn't set, existing feature choices are kept.
- Shared provider contracts for API keys, connection tests, image models and worker streaming, used by the provider modules and Hyvä AI Worker. OpenAI, Gemini and Anthropic keys can also come from `HYVA_AI_<PROVIDER>_API_KEY` environment variables.
- A **Test saved connection** button for each provider.

### Changed
- The Settings page opens with a Getting started overview, and the model picker has search and **Show older models**.
- Direct PHP requests are limited by the time left in the PHP request.

### Fixed
- The Hyvä AI configuration tab logo no longer returns a 404 after `setup:static-content:deploy -s compact`.
- Removed a link to a missing `model-picker.css`, which logged a console error for each provider field.

## [1.2.0] - 2026-07-03

### Added
- New ToolCapableProviderInterface so Providers can be marked as "Tools are available", see the [Anthropic provider](https://gitlab.hyva.io/hyva-themes/ai/module-ai-anthropic/)

## [1.1.0] - 2026-06-30

### Added
- Configuration for Runtime Safeguards to limit the number of concurrent AI requests and the timeout for each request.
As AI API requests can take several seconds to complete, this makes sure that the rest of the site stays responsive.
- New system config tab and logo

## [1.0.0] - 2026-02-03

### Added

- Initial implementation of the AI framework to allow providers and their configuration to be created in a standardized way
