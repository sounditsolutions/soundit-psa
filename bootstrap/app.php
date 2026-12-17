<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Support\Facades\Route;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        then: function () {
            Route::middleware('web')
                ->prefix('portal')
                ->group(base_path('routes/portal.php'));
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->prepend(\App\Http\Middleware\SigningResponseHeaders::class);
        // Trusted proxy addresses live in config/trustedproxy.php (127.0.0.1
        // plus Cloudflare's published ranges). TrustCloudflareHop trusts only
        // the connecting address, and only when it is in that list, so the
        // visitor is the right-most X-Forwarded-For entry. Only
        // X-Forwarded-For is read: scheme, host, port and prefix are never
        // taken from forwarded headers. (Before this change a proxy at
        // 127.0.0.1 could also set those.)
        $middleware->replace(\Illuminate\Http\Middleware\TrustProxies::class, \App\Http\Middleware\TrustCloudflareHop::class);
        $middleware->trustProxies(headers: \Illuminate\Http\Request::HEADER_X_FORWARDED_FOR);
        $middleware->web(append: [
            \App\Http\Middleware\CheckStorageHealth::class,
        ]);
        // wiki_update_page append mode stores body_md verbatim after the existing
        // body, so the caller's leading or trailing newline is part of the join.
        // The global trim would drop it and run two pieces together. Only that one
        // call shape skips the trim; replace mode and every other request are
        // trimmed exactly as before. The tool trims slug, title and change_summary
        // itself. The mode is compared trimmed with the same Str::trim the trim
        // middleware uses (it also strips NBSP and zero-width characters), so a
        // padded mode ("append ", or padded with NBSP or a zero-width space) also
        // skips the trim: the tool then sees the padded value and refuses it as an
        // unknown mode, instead of the trim turning it into a working append.
        $middleware->trimStrings(except: [
            fn (\Illuminate\Http\Request $request): bool => $request->is('api/mcp/staff')
                && $request->input('method') === 'tools/call'
                && $request->input('params.name') === 'wiki_update_page'
                && is_string($mode = $request->input('params.arguments.mode'))
                && \Illuminate\Support\Str::trim($mode) === 'append',
        ]);
        $middleware->alias([
            'admin' => \App\Http\Middleware\RequireAdmin::class,
            'assistant.enabled' => \App\Http\Middleware\AssistantEnabled::class,
            'portal.enabled' => \App\Http\Middleware\PortalEnabled::class,
            'portal.auth' => \App\Http\Middleware\PortalAuthenticate::class,
            'portal.scope' => \App\Http\Middleware\PortalClientScope::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // Never flash a credential back into the session.
        //
        // A failed validate() redirects withInput(), and the framework's
        // own $dontFlash list carries exactly three entries:
        // current_password, password and password_confirmation. Every other
        // submitted field -- including an API key, a webhook secret or an
        // admin password -- is written to the session's _old_input so the
        // form can be repopulated. SESSION_ENCRYPT is false, so that value
        // is serialised to the session driver in the clear and outlives the
        // request that failed by the length of the session.
        //
        // This is registered once, here, rather than guarded per action.
        // The alternative is a hand-written strip in every controller method
        // that accepts a secret, which is a rule enforced by ~20 separate
        // remembering-to-do-its and silently absent from the next one
        // written. Registering it against the handler covers every validation
        // failure, FormRequests included, and ones that do not exist yet. It
        // does NOT cover an action that calls ->withInput() itself:
        // RedirectResponse::withInput() flashes the whole request and never
        // consults this list, so such an action must strip the secret
        // locally, as PreferencesController does for sip_password.
        //
        // A local strip is still correct where an action wants the secret
        // out of the request entirely rather than only out of the flash;
        // LITSRMM does that. This list is the floor, not a replacement.
        //
        // Names are the validated field names, not the Setting keys they are
        // stored under. Deliberately excluded: assistant_daily_token_limit,
        // triage_daily_token_limit, triage_max_tokens_per_run and max_tokens
        // (integer budgets), generate_secret and has_secret (booleans), and
        // mcp_token_label (a display label). Those carry a credential-shaped
        // NAME and no credential; suppressing them would break form
        // repopulation for no gain.
        //
        // 'credentials' is the client vault, and its editor is prefilled with
        // the stored copy, so an unflashed edit would be replaced without any
        // sign. clients/_form.blade.php shows a notice when that happens.
        //
        // Two names here carry no credential affix at all, so a sweep keyed on
        // _key/_secret/_token/password will not find them. Both are secrets:
        //
        //   'token' is the portal password-reset token (PortalAuthController
        //   validates a bare 'token'). It is single-use and short-lived, but a
        //   failed reset -- a weak new password, a mismatched confirmation --
        //   flashes a still-valid reset token into the session, and the token
        //   is the whole authentication for that request. Nothing repopulates
        //   from it: the form sources the token from the route parameter, not
        //   from old input, so unflashing it costs nothing.
        //
        //   'keys' is the PowerDMARC per-client API key map ('keys[<client
        //   id>]' in the form, vendor JWTs over 1300 characters). An array is
        //   flashed whole, so one failed submit writes every operator-entered
        //   key for every client into _old_input. That form re-renders from
        //   the stored rows behind a mask and never reads old('keys'), so it
        //   also repopulates unaffected.
        //
        // Neither name is used for anything else in a validation rule: they
        // are unambiguous here, which is why the plain names are safe to list.
        $exceptions->dontFlash([
            'api_key',
            'api_secret',
            'api_token',
            'auth_token',
            'client_secret',
            'comet_admin_password',
            'comet_backup_password',
            'credentials',
            'hdb_api_key',
            'hdb_password',
            'hdb_totp_secret',
            'install_account_token',
            'keys',
            'mcp_client_secret',
            'openai_api_key',
            'secret',
            'secret_key',
            'signing_secret',
            'sip_password',
            'teams_bot_client_secret',
            'technician_teams_webhook_url',
            'token',
            'totp_secret',
            'user_api_key',
            'user_api_secret',
            'wake_secret',
            'webhook_secret',
            'webhook_verifier_token',
        ]);
    })->create();
