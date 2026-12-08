<?php

namespace App\Services\Cipp;

use App\Support\SafeUrlInspector;
use Illuminate\Contracts\Cache\Repository as CacheInterface;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class CippRestWriteClient
{
    private const TOKEN_CACHE_KEY = 'cipp_rest_write_oauth_token';

    /**
     * The group types CIPP's ListGroups projection derives — these exact
     * strings route Invoke-EditGroup's Exchange-vs-Graph arms.
     *
     * @var array<int, string>
     */
    private const GROUP_MEMBERSHIP_TYPES = ['Microsoft 365', 'Mail-Enabled Security', 'Security', 'Distribution List'];

    /** @var callable */
    private $resolver;

    public function __construct(
        private readonly array $config,
        private readonly CacheInterface $cache,
        ?callable $resolver = null,
    ) {
        $this->resolver = $resolver ?? 'gethostbynamel';
    }

    /** @return array<int|string, mixed> */
    public function setUserSignInState(string $tenantFilter, string $userId, bool $enabled): array
    {
        return $this->send('api/ExecDisableUser', [
            'tenantFilter' => $tenantFilter,
            'ID' => $userId,
            'Enable' => $enabled,
        ]);
    }

    /** @return array<int|string, mixed> */
    public function revokeUserSessions(string $tenantFilter, string $userId, string $userPrincipalName): array
    {
        return $this->send('api/ExecRevokeSessions', [
            'tenantFilter' => $tenantFilter,
            'id' => $userId,
            'Username' => $userPrincipalName,
        ]);
    }

    /**
     * Remove every removable MFA method from one user through api/ExecResetMFA.
     *
     * Older CIPP builds answered HTTP 200 with failure text in Results, so the
     * body is captured and read by confirmMfaResetWrite(); a 200 without the
     * vendor's success line is never reported as done.
     *
     * @return array{success: true, status: int, no_change?: true}
     */
    public function removeUserMfaMethods(string $tenantFilter, string $userPrincipalName): array
    {
        $response = $this->send('api/ExecResetMFA', [
            'tenantFilter' => $tenantFilter,
            'ID' => $userPrincipalName,
        ], captureBody: true);

        return $this->confirmMfaResetWrite($response, $userPrincipalName);
    }

    /**
     * Read an ExecResetMFA answer and fail closed on anything but the vendor's
     * own all-methods success line.
     *
     * Vendor source, KelvinTegelaar/CIPP-API@4796609f:
     *  - Modules/CIPPHTTP/Public/Entrypoints/HTTP Functions/Identity/Administration/Users/Invoke-ExecResetMFA.ps1:26-38
     *    calls Remove-CIPPUserMFA and returns Body @{ Results = $Result }: one
     *    string, not a list. OK on return; a throw goes through
     *    Get-CippErrorStatusCode (400/403/404/503/500), which send() already
     *    raises as CippWriteHttpException. Older builds returned the failure
     *    text with a 200 (Remove-CIPPUserMFA history, f15b13d927 "Support
     *    throw for Remove-CIPPUserMFA too"); this reader closes that path.
     *  - Modules/CIPPCore/Public/Remove-CIPPUserMFA.ps1, line by line:
     *    - :129 "Successfully removed MFA methods (<types>) for user <upn>.
     *      User must supply MFA at next logon": every DELETE succeeded. The
     *      only success.
     *    - :127 "Successfully removed MFA method (<type>) for user <upn>": the
     *      single-MethodId form. This client never sends MethodId
     *      (Invoke-ExecResetMFA.ps1:17,24), so the line cannot answer this
     *      request; read as unknown.
     *    - :119 "Successfully removed MFA methods (…) for user <upn>. However,
     *      failed to remove (…). User may still have MFA methods assigned.":
     *      some DELETEs succeeded, so it is never not-applied; unknown.
     *    - :121 "Failed to remove MFA methods (…) for user <upn>": every DELETE
     *      threw (:107-114). New-GraphPOSTRequest throws on any non-2xx,
     *      including a timeout or 5xx after which Graph may have deleted, and
     *      the line does not carry the status; unknown.
     *    - :47 "Failed to get MFA methods for user <upn>. Error: …": thrown by
     *      the method listing (:43-50) before any DELETE; not applied.
     *    - :87 "No MFA methods found for user <upn>": returned (:83-91) when
     *      the method listing shows nothing removable (a password is never
     *      removable, :52), before any DELETE. The end state asked for holds
     *      by the vendor's own read and nothing was written: a confirmed
     *      no change, returned as no_change => true, like ExecBulkLicense's
     *      "No license changes needed" in confirmLicenseWrite(). Only the
     *      exact line naming the UPN sent; any other form is unknown.
     *    - :85 "No removable MFA method with id …": MethodId form, never
     *      sent; unknown.
     *  - anything else (a non-array body, no Results, another count, an
     *    unknown line, or a 3xx, which send() does not treat as failed because
     *    redirects are not followed): unknown.
     *
     * Success and no change are matched on the whole line, anchored at both
     * ends and naming the UPN this client sent (Invoke-ExecResetMFA.ps1:15,20
     * passes ID through as UserPrincipalName), never on a word such as
     * "Successfully" or "Failed". The partial line :119 begins with the same
     * words as :129, so any line containing "However, failed to remove" is
     * refused as unknown before the success line is tested at all.
     *
     * @param  array{status: int, body: mixed}  $response
     * @return array{success: true, status: int, no_change?: true}
     */
    private function confirmMfaResetWrite(array $response, string $userPrincipalName): array
    {
        $endpoint = 'api/ExecResetMFA';
        $status = (int) $response['status'];

        if ($status < 200 || $status > 299) {
            throw new CippWriteUnconfirmedException($endpoint, CippWriteUnconfirmedException::UNKNOWN, "HTTP {$status}");
        }

        $body = $response['body'] ?? null;
        $results = is_array($body) ? ($body['Results'] ?? null) : null;
        if (is_string($results)) {
            $results = [$results];
        }
        if (! is_array($results) || count($results) !== 1 || ! is_string(reset($results))) {
            throw new CippWriteUnconfirmedException($endpoint, CippWriteUnconfirmedException::UNKNOWN);
        }

        $line = trim((string) reset($results));

        // Remove-CIPPUserMFA.ps1:119: some methods were removed, some were not.
        // Refused first; the anchored success match below refuses it as well.
        if (str_contains($line, 'However, failed to remove')) {
            throw new CippWriteUnconfirmedException($endpoint, CippWriteUnconfirmedException::UNKNOWN, $line);
        }

        // Remove-CIPPUserMFA.ps1:129.
        $success = '/^Successfully removed MFA methods \([^()]+\) for user '
            .preg_quote($userPrincipalName, '/')
            .'\. User must supply MFA at next logon$/';
        if (preg_match($success, $line) === 1) {
            return ['success' => true, 'status' => $status];
        }

        // :87, exact, for this user: nothing to remove, nothing written.
        if ($line === 'No MFA methods found for user '.$userPrincipalName) {
            return ['success' => true, 'status' => $status, 'no_change' => true];
        }

        // :47, thrown by the method listing before any DELETE was sent.
        if (str_starts_with($line, 'Failed to get MFA methods for user ')) {
            throw new CippWriteUnconfirmedException($endpoint, CippWriteUnconfirmedException::NOT_APPLIED, $line);
        }

        // :121, :127, :85, an :87 line for another user, and any unknown line.
        throw new CippWriteUnconfirmedException($endpoint, CippWriteUnconfirmedException::UNKNOWN, $line);
    }

    /** @return array<int|string, mixed> */
    public function setLegacyPerUserMfa(string $tenantFilter, string $userPrincipalName, string $userId, string $state): array
    {
        return $this->send('api/ExecPerUserMFA', [
            'tenantFilter' => $tenantFilter,
            'userPrincipalName' => $userPrincipalName,
            'userId' => $userId,
            'State' => $state,
        ]);
    }

    /**
     * Assign one SKU to one user through api/ExecBulkLicense.
     *
     * That endpoint answers HTTP 200 whether or not it wrote, so the body is
     * captured and read by confirmLicenseWrite(); a 200 without the vendor's
     * success line is never reported as done.
     *
     * @return array{success: true, status: int, no_change: bool}
     */
    public function assignUserLicense(string $tenantFilter, string $userId, string $skuId): array
    {
        $response = $this->send('api/ExecBulkLicense', [[
            'tenantFilter' => $tenantFilter,
            'userIds' => [$userId],
            'LicenseOperation' => 'Add',
            'Licenses' => [['value' => $skuId]],
            'LicensesToRemove' => [],
            'RemoveAllLicenses' => false,
            'ReplaceAllLicenses' => false,
        ]], captureBody: true);

        return $this->confirmLicenseWrite($response, 'Add');
    }

    /**
     * Remove one SKU from one user through api/ExecBulkLicense. Same body
     * rule as assignUserLicense(), plus one extra outcome: no_change, when CIPP
     * found the user did not hold the SKU and so made no write.
     *
     * @return array{success: true, status: int, no_change: bool}
     */
    public function removeUserLicense(string $tenantFilter, string $userId, string $skuId): array
    {
        $response = $this->send('api/ExecBulkLicense', [[
            'tenantFilter' => $tenantFilter,
            'userIds' => [$userId],
            'LicenseOperation' => 'Remove',
            'Licenses' => [],
            'LicensesToRemove' => [['value' => $skuId]],
            'RemoveAllLicenses' => false,
            'ReplaceAllLicenses' => false,
        ]], captureBody: true);

        return $this->confirmLicenseWrite($response, 'Remove');
    }

    /**
     * Read an ExecBulkLicense answer for ONE user and fail closed on anything
     * but the vendor's own success line.
     *
     * Vendor source, CIPP-API master 7c756b0d (Invoke-ExecBulkLicense.ps1 and
     * Set-CIPPUserLicense.ps1): the status stays OK and the outcome is only in
     * Results. One user goes in, so exactly one line is expected:
     *  - "Successfully set licenses for <upn>…" (also the form after a
     *    usage-location retry): the write succeeded.
     *  - "User <id> not found in tenant <t>" / "No valid user ID found…":
     *    emitted before Set-CIPPUserLicense is called, so nothing was written.
     *  - "No license changes needed for user <upn>": Remove only (Add does not
     *    filter its list). The user did not hold the SKU in CIPP's lookup, so
     *    no write was made; reported as no_change, not as a removal.
     *  - "Failed to assign licenses for user <upn>…": Graph answered non-2xx
     *    for the assignLicense request. The line does not carry that status,
     *    and New-GraphBulkRequest retries only 429/503/504 before handing the
     *    last status back, so a server-side timeout reads the same as a
     *    refusal: unknown. The "after setting usage location" form has also
     *    sent a usageLocation PATCH first.
     *  - "Failed to process bulk license operation for tenant…": the inner
     *    catch; Set-CIPPUserLicense threw part-way, so unknown.
     *  - anything else (another count, an unknown line, a non-array body, or
     *    a 3xx, which send() does not treat as failed because redirects are
     *    not followed): unknown.
     *
     * @param  array{status: int, body: mixed}  $response
     * @return array{success: true, status: int, no_change: bool}
     */
    private function confirmLicenseWrite(array $response, string $operation): array
    {
        $endpoint = 'api/ExecBulkLicense';
        $status = (int) $response['status'];

        if ($status < 200 || $status > 299) {
            throw new CippWriteUnconfirmedException($endpoint, CippWriteUnconfirmedException::UNKNOWN, "HTTP {$status}");
        }

        $body = $response['body'] ?? null;
        $results = is_array($body) ? ($body['Results'] ?? null) : null;
        if (is_string($results)) {
            $results = [$results];
        }
        if (! is_array($results) || count($results) !== 1 || ! is_string(reset($results))) {
            throw new CippWriteUnconfirmedException($endpoint, CippWriteUnconfirmedException::UNKNOWN);
        }

        $line = ltrim((string) reset($results));

        if (str_starts_with($line, 'Successfully set licenses for ')) {
            return ['success' => true, 'status' => $status, 'no_change' => false];
        }
        if ($operation === 'Remove' && str_starts_with($line, 'No license changes needed for user ')) {
            return ['success' => true, 'status' => $status, 'no_change' => true];
        }
        if ((str_starts_with($line, 'User ') && str_contains($line, ' not found in tenant '))
            || str_starts_with($line, 'No valid user ID found in request')) {
            throw new CippWriteUnconfirmedException($endpoint, CippWriteUnconfirmedException::NOT_APPLIED, $line);
        }

        throw new CippWriteUnconfirmedException(
            $endpoint,
            CippWriteUnconfirmedException::UNKNOWN,
            $line,
            usageLocationMayHaveChanged: str_starts_with($line, 'Failed to assign licenses for user ')
                && str_contains($line, ' after setting usage location'),
        );
    }

    /** @return array<int|string, mixed> */
    public function convertMailbox(string $tenantFilter, string $userPrincipalName, string $mailboxType): array
    {
        return $this->send('api/ExecConvertMailbox', [
            'tenantFilter' => $tenantFilter,
            'ID' => $userPrincipalName,
            'MailboxType' => $mailboxType,
        ]);
    }

    /** @return array<int|string, mixed> */
    public function setMailboxForwardingInternal(string $tenantFilter, string $userPrincipalName, string $targetUserPrincipalName, bool $keepCopy): array
    {
        return $this->send('api/ExecEmailForward', [
            'tenantFilter' => $tenantFilter,
            'userID' => $userPrincipalName,
            'ForwardInternal' => $targetUserPrincipalName,
            'ForwardExternal' => null,
            'forwardOption' => 'internalAddress',
            'KeepCopy' => $keepCopy ? 'true' : 'false',
        ]);
    }

    /** @return array<int|string, mixed> */
    public function setMailboxForwardingExternal(string $tenantFilter, string $userPrincipalName, string $externalSmtpAddress, bool $keepCopy): array
    {
        return $this->send('api/ExecEmailForward', [
            'tenantFilter' => $tenantFilter,
            'userID' => $userPrincipalName,
            'ForwardInternal' => null,
            'ForwardExternal' => $externalSmtpAddress,
            'forwardOption' => 'ExternalAddress',
            'KeepCopy' => $keepCopy ? 'true' : 'false',
        ]);
    }

    /** @return array<int|string, mixed> */
    public function disableMailboxForwarding(string $tenantFilter, string $userPrincipalName): array
    {
        return $this->send('api/ExecEmailForward', [
            'tenantFilter' => $tenantFilter,
            'userID' => $userPrincipalName,
            'ForwardInternal' => null,
            'ForwardExternal' => null,
            'forwardOption' => 'disabled',
            'KeepCopy' => 'false',
        ]);
    }

    /** @return array<int|string, mixed> */
    public function setMailboxGalVisibility(string $tenantFilter, string $userPrincipalName, bool $hidden): array
    {
        return $this->send('api/ExecHideFromGAL', [
            'tenantFilter' => $tenantFilter,
            'ID' => $userPrincipalName,
            'HideFromGAL' => $hidden,
        ]);
    }

    /**
     * Reset one user's M365 password. Returns the captured response body so the
     * caller can read the server-generated temp password from Results.copyField.
     *
     * @return array<int|string, mixed>
     */
    public function resetUserPassword(string $tenantFilter, string $userPrincipalName, bool $mustChange): array
    {
        return $this->send('api/ExecResetPass', [
            'tenantFilter' => $tenantFilter,
            'ID' => $userPrincipalName,
            'MustChange' => $mustChange,
        ], captureBody: true);
    }

    /**
     * Create ONE new M365 user via CIPP's AddUser endpoint and return the
     * captured response body so the caller can read the created UPN and the
     * CIPP-generated temp password from the Results copyField entries.
     *
     * Source shape (CIPP-API Invoke-AddUser.ps1 → New-CIPPUserTask.ps1 →
     * New-CippUser.ps1): POST api/AddUser with a UserObj body; the UPN is
     * composed upstream as "{username}@{Domain}" (a plain Domain string wins
     * over the frontend's PrimDomain.value autocomplete shape), so both the
     * tenantFilter AND the UPN domain here are the server-resolved tenant —
     * a caller can never plant an identity in another domain. The password
     * key is deliberately omitted: CIPP generates one (New-passwordString,
     * PwPush-aware) and returns it once in Results[].copyField. MustChangePass
     * is pinned true (passwordProfile.forceChangePasswordNextSignIn) — every
     * account is born with a must-change temp credential. An optional single
     * license rides as the licenses [{value}] autocomplete shape and is
     * assigned post-create by CIPP (Set-CIPPUserLicense); a failed license
     * step reports a "Failed …" Results string while the create itself has
     * already succeeded (HTTP 200), so reported-failure guarding is left to
     * the caller, which must still deliver the password. A failed CREATE
     * returns HTTP 500 and send() throws.
     *
     * @return array<int|string, mixed>
     */
    public function createUser(
        string $tenantFilter,
        string $username,
        string $domain,
        string $displayName,
        string $givenName,
        string $surname,
        ?string $usageLocation,
        ?string $licenseSkuId,
    ): array {
        if (trim($username) === '') {
            throw new CippWriteNotSentException('New user username (UPN local part) is required');
        }
        if (trim($domain) === '') {
            throw new CippWriteNotSentException('New user UPN domain is required');
        }
        if (trim($displayName) === '') {
            throw new CippWriteNotSentException('New user display name is required');
        }

        $body = [
            'tenantFilter' => $tenantFilter,
            'username' => $username,
            'Domain' => $domain,
            'displayName' => $displayName,
            'givenName' => $givenName,
            'surname' => $surname,
            'MustChangePass' => true,
        ];

        if ($usageLocation !== null && trim($usageLocation) !== '') {
            $body['usageLocation'] = $usageLocation;
        }

        if ($licenseSkuId !== null && trim($licenseSkuId) !== '') {
            $body['licenses'] = [['value' => $licenseSkuId]];
        }

        return $this->send('api/AddUser', $body, captureBody: true);
    }

    /** @return array<int|string, mixed> */
    public function setMailboxOutOfOffice(
        string $tenantFilter,
        string $userPrincipalName,
        string $state,
        ?string $internalMessage,
        ?string $externalMessage,
        ?string $startTime,
        ?string $endTime,
        ?string $timezone,
    ): array {
        $body = [
            'tenantFilter' => $tenantFilter,
            'userId' => $userPrincipalName,
            'AutoReplyState' => $state,
        ];

        if ($internalMessage !== null && trim($internalMessage) !== '') {
            $body['InternalMessage'] = $internalMessage;
        }
        if ($externalMessage !== null && trim($externalMessage) !== '') {
            $body['ExternalMessage'] = $externalMessage;
        }
        if ($state === 'Scheduled') {
            $body['StartTime'] = $startTime;
            $body['EndTime'] = $endTime;
        }
        if ($timezone !== null && trim($timezone) !== '') {
            $body['timezone'] = $timezone;
        }

        return $this->send('api/ExecSetOoO', $body);
    }

    /**
     * Grant or remove a single mailbox delegate permission (FullAccess, Send-As,
     * or Send-on-Behalf) for one trustee on one mailbox via CIPP's
     * ExecEditMailboxPermissions endpoint. Each permission bucket is an array of
     * {value,label} entries (CIPP autocomplete shape); exactly one bucket is
     * populated per call and the rest are sent empty. FullAccess grants choose
     * between auto-map (AddFullAccess) and no-auto-map (AddFullAccessNoAutoMap).
     *
     * @param  string  $permission  one of full_access|send_as|send_on_behalf
     * @param  string  $operation  one of grant|remove
     * @return array<int|string, mixed>
     */
    public function setMailboxDelegate(string $tenantFilter, string $mailboxUserPrincipalName, string $trusteeUserPrincipalName, string $permission, string $operation, bool $autoMap): array
    {
        if (trim($trusteeUserPrincipalName) === '') {
            throw new CippWriteNotSentException('Mailbox delegate trustee UPN is required');
        }

        $body = [
            'TenantFilter' => $tenantFilter,
            'UserID' => $mailboxUserPrincipalName,
            'AddFullAccess' => [],
            'AddFullAccessNoAutoMap' => [],
            'RemoveFullAccess' => [],
            'AddSendAs' => [],
            'RemoveSendAs' => [],
            'AddSendOnBehalf' => [],
            'RemoveSendOnBehalf' => [],
        ];

        $entry = [['value' => $trusteeUserPrincipalName, 'label' => $trusteeUserPrincipalName]];

        // Each arm gates on BOTH permission and operation so an unrecognized
        // operation falls through to the throw rather than silently removing.
        $bucket = match (true) {
            $permission === 'full_access' && $operation === 'grant' && $autoMap => 'AddFullAccess',
            $permission === 'full_access' && $operation === 'grant' => 'AddFullAccessNoAutoMap',
            $permission === 'full_access' && $operation === 'remove' => 'RemoveFullAccess',
            $permission === 'send_as' && $operation === 'grant' => 'AddSendAs',
            $permission === 'send_as' && $operation === 'remove' => 'RemoveSendAs',
            $permission === 'send_on_behalf' && $operation === 'grant' => 'AddSendOnBehalf',
            $permission === 'send_on_behalf' && $operation === 'remove' => 'RemoveSendOnBehalf',
            default => throw new CippWriteNotSentException("Unsupported mailbox delegate permission/operation {$permission}/{$operation}"),
        };

        $body[$bucket] = $entry;

        return $this->send('api/ExecEditMailboxPermissions', $body);
    }

    /** Read one role by template id, refusing an unverified role or membership shape. */
    public function strictDirectoryRole(string $tenantFilter, string $templateId): array
    {
        // Invoke-ListRoles.ps1 at 5efb2f9d: bare list, roleTemplateId, Members[].id.
        $status = 0;
        try {
            $url = $this->endpointUrl('api/ListRoles');
            $options = $this->safeRequestOptions($url);
            $response = Http::timeout(60)->acceptJson()->withOptions($options)
                ->withToken($this->getToken())->get($url, ['tenantFilter' => $tenantFilter]);
            $status = $response->status();
            $body = json_decode($response->body());
            if (! $response->successful() || ! is_array($body)) {
                throw new CippClientException('could not verify current role membership');
            }
            $matches = array_values(array_filter($body, fn ($row) => is_object($row)
                && is_string($row->roleTemplateId ?? null)
                && strcasecmp($row->roleTemplateId, $templateId) === 0));
            if (count($matches) !== 1 || ! is_array($matches[0]->Members ?? null)
                || ! is_string($matches[0]->DisplayName ?? null)) {
                throw new CippClientException('could not verify current role membership');
            }
            foreach ($matches[0]->Members as $member) {
                if (! is_object($member) || ! is_string($member->id ?? null) || trim($member->id) === '') {
                    throw new CippClientException('could not verify current role membership');
                }
            }

            return ['DisplayName' => $matches[0]->DisplayName, 'Members' => array_map(fn ($member) => (array) $member, $matches[0]->Members)];
        } catch (CippWriteNotSentException $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw new CippClientException('could not verify current role membership (status '.$status.'; '.get_class($e).')');
        }
    }

    /** Queue only; the two scheduler receipts are not proof of a grant. */
    public function queueJitRoleGrant(string $tenantFilter, string $userId, string $templateId, int $endDate, string $reason): array
    {
        if (trim($userId) === '' || trim($templateId) === '') {
            throw new CippWriteNotSentException('Directory role user and template ids are required');
        }
        // Invoke-ExecJITAdmin.ps1 at 5efb2f9d: existing user, run-now branch,
        // Results mixed list with enable and RemoveRoles scheduler receipts.
        $reply = $this->send('api/ExecJITAdmin', [
            'tenantFilter' => $tenantFilter,
            'userAction' => 'existing',
            'existingUser' => ['value' => $userId],
            'AdminRoles' => [['value' => $templateId]],
            'StartDate' => now()->timestamp - 60,
            'EndDate' => $endDate,
            'ExpireAction' => ['value' => 'RemoveRoles'],
            'UseTAP' => false,
            'GroupMemberships' => [],
            'Reason' => $reason,
        ], captureBody: true);
        $results = $reply['body']['Results'] ?? null;
        $queued = false;
        $expiry = false;
        if ($reply['status'] >= 200 && $reply['status'] < 300 && is_array($results) && array_is_list($results)) {
            foreach ($results as $line) {
                if (is_string($line)) {
                    $queued = $queued || str_starts_with($line, 'Queued JIT Admin enable task');
                    $expiry = $expiry || str_starts_with($line, 'Scheduling JIT Admin RemoveRoles task');
                }
            }
        }
        if ($queued && ! $expiry) {
            throw new CippWriteUnconfirmedException('api/ExecJITAdmin', CippWriteUnconfirmedException::UNKNOWN, confirmedPart: 'jit_enable_queued');
        }
        if (! $queued || ! $expiry) {
            throw new CippWriteUnconfirmedException('api/ExecJITAdmin', CippWriteUnconfirmedException::UNKNOWN);
        }

        return ['status' => 'queued_unverified'];
    }

    /**
     * List the tenant's ACTIVATED Entra directory roles with their members via
     * CIPP's ListRoles endpoint. Read support for the directory-role removal
     * write: the caller-facing tool accepts only the universal role TEMPLATE id,
     * and this read is how execution re-finds that role's row (and re-verifies
     * name + membership) at approval time.
     *
     * Source shape (CIPP-API Invoke-ListRoles.ps1): GET api/ListRoles?tenantFilter=X
     * returning a bare array of {Id, roleTemplateId, DisplayName, Description,
     * Members: [{displayName, userPrincipalName, id}], SID}.
     *
     * @return array<int, mixed>
     */
    public function listDirectoryRoles(string $tenantFilter): array
    {
        $body = $this->sendGet('api/ListRoles', ['tenantFilter' => $tenantFilter]);

        if (array_is_list($body)) {
            return $body;
        }

        // Defensive: some CIPP endpoints wrap list payloads as {"Results": [...]}.
        $results = $body['Results'] ?? null;

        return is_array($results) && array_is_list($results) ? $results : [];
    }

    /**
     * Remove ONE user from ONE assigned Entra directory (admin) role via CIPP's
     * ExecRemoveAdminRole endpoint. RoleTemplateId must be the role's TEMPLATE
     * id, read from the tenant's listDirectoryRoles row (its roleTemplateId),
     * never a caller-supplied value; RoleName is the resolved display name CIPP
     * uses for its own log line; the single Users entry follows the CIPP
     * autocomplete {value,label} shape with the server-derived user object id
     * and UPN.
     *
     * Source shape (CIPP-API Invoke-ExecRemoveAdminRole.ps1): the endpoint reads
     * RoleId or RoleTemplateId. With RoleTemplateId set it runs, per user, Graph
     * DELETE /v1.0/directoryRoles(roleTemplateId='{RoleTemplateId}')/members/{UserId}/$ref;
     * with only RoleId it treats RoleId as a directoryRole OBJECT id. RoleId is
     * never sent: the ListRoles Id is a role-definition id, not that object id
     * (#7238). CIPP returns HTTP 500 when any removal fails (send() then throws).
     *
     * @return array<int|string, mixed>
     */
    public function removeDirectoryRoleMember(string $tenantFilter, string $roleTemplateId, string $roleName, string $userId, string $userPrincipalName): array
    {
        if (trim($roleTemplateId) === '') {
            throw new CippWriteNotSentException('Directory role template id is required');
        }
        if (trim($userId) === '') {
            throw new CippWriteNotSentException('Directory role member user id is required');
        }

        return $this->send('api/ExecRemoveAdminRole', [
            'tenantFilter' => $tenantFilter,
            'RoleTemplateId' => $roleTemplateId,
            'RoleName' => $roleName,
            'Users' => [['value' => $userId, 'label' => $userPrincipalName]],
        ]);
    }

    /**
     * List one user's LIVE Exchange inbox rules via CIPP's ListUserMailboxRules
     * endpoint. Read support for the mailbox-rule removal write: the
     * caller-facing tool accepts only a rule NAME, and this read is how
     * execution resolves it to the rule's upstream Identity (and refuses
     * missing or ambiguous names) at approval time.
     *
     * Source shape (CIPP-API): GET api/ListUserMailboxRules with TenantFilter
     * and UserID runs Get-InboxRule -Mailbox $UserID — a LIVE Exchange call
     * scoped to one mailbox server-side (see CippMcpToolRelay's TOOL_MAP notes
     * distinguishing it from the cache-backed tenant-wide ListMailboxRules).
     * Because it is live it should never answer with a queue marker, but the
     * queue guard runs anyway (listMailQuarantine precedent, psa-lmex):
     * guarding at the source keeps a "still loading" reply from ever reading
     * as "this mailbox has no such rule" — today that polarity is merely a
     * decline for the wrong reason on the removal gate, but the day this read
     * backs an answer it would be a false all-clear.
     *
     * Same rule for the payload SHAPE, and it reaches ALL THE WAY DOWN TO THE
     * ELEMENTS. Only a list of rule OBJECTS, or a {"Results": [...]} envelope
     * of them, is a rule listing: an HTTP-200 error envelope ({"Results":
     * "Failed to connect to Exchange"}), a non-array body, a list carrying any
     * non-array element (CIPP answers a failed Exchange call 200 with the error
     * as a bare STRING in a list — `["Failed to connect to Exchange"]`), or any
     * other drift THROWS. Collapsing those to [] would surface to the approver
     * as "no inbox rule named X exists on this mailbox" — a degraded read
     * reading as a clean mailbox, the exact polarity psa-7lgo rule 3 forbids.
     * Filtering the bad elements out instead of throwing is the same fault one
     * level down: it turns a listing that could not be read into a SHORTER
     * listing that reads as authoritative.
     *
     * KNOWN RESIDUAL, stated rather than hidden: a bare `200 {}` is NOT
     * distinguishable here from a genuinely empty mailbox. sendGet() hands back
     * an already-decoded body and PHP's associative json_decode maps both `{}`
     * and `[]` to the same empty array, so this method cannot tell them apart;
     * `[]` is a real answer (a mailbox with no rules) and must not refuse, so
     * the pair resolves to "empty". Closing it needs the RAW body at the
     * sendGet() layer, which every CIPP read shares — a change with a blast
     * radius well beyond this verb, and not one to slip in alongside it.
     *
     * @return array<int, array<string, mixed>>
     */
    public function listUserMailboxRules(string $tenantFilter, string $userPrincipalName): array
    {
        if (trim($userPrincipalName) === '') {
            throw new CippClientException('Mailbox owner UPN is required');
        }

        $body = $this->sendGet('api/ListUserMailboxRules', [
            'TenantFilter' => $tenantFilter,
            'UserID' => $userPrincipalName,
        ], requireArrayBody: true);

        CippQueueGuard::assertNotQueueBacked($body);

        if (array_is_list($body)) {
            return self::assertMailboxRuleRows($body);
        }

        // Defensive: some CIPP endpoints wrap list payloads as {"Results": [...]}.
        $results = $body['Results'] ?? null;

        if (is_array($results) && array_is_list($results)) {
            return self::assertMailboxRuleRows($results);
        }

        // Not a listing — a DEGRADED read, never an empty mailbox. See the
        // docblock: the removal gate reports emptiness as "no such rule exists",
        // so this must scream rather than fail open.
        throw new CippClientException('CIPP read api/ListUserMailboxRules returned an unrecognized payload; the mailbox rule listing could not be read.');
    }

    /**
     * Every element of a rule listing must itself be a rule object. A scalar in
     * the list is upstream reporting a failure in the shape of data — dropping
     * it would hand the removal gate a listing it can only read as "this rule
     * is not here". Refuse the whole listing instead; see listUserMailboxRules'
     * docblock.
     *
     * @param  array<int, mixed>  $rows
     * @return array<int, array<string, mixed>>
     */
    private static function assertMailboxRuleRows(array $rows): array
    {
        foreach ($rows as $row) {
            if (! is_array($row)) {
                throw new CippClientException('CIPP read api/ListUserMailboxRules returned a non-object entry in the mailbox rule listing; the listing could not be read.');
            }
        }

        return array_values($rows);
    }

    /**
     * Remove ONE inbox rule from ONE user's mailbox via CIPP's
     * ExecRemoveMailboxRule endpoint. ruleId must be the rule's upstream
     * Identity resolved from listUserMailboxRules — never a caller-supplied
     * value — and ruleName the matched rule's actual upstream name (used only
     * in CIPP's own log/result line).
     *
     * Source shape (CIPP-API master, verified 2026-08-19 —
     * Invoke-ExecRemoveMailboxRule.ps1 + Remove-CIPPMailboxRule.ps1 single-rule
     * arm): POST api/ExecRemoveMailboxRule with TenantFilter, userPrincipalName,
     * ruleId, ruleName. Upstream computes MailboxObjectId = ruleId.Split('\')[0]
     * and calls Remove-CIPPMailboxRule WITHOUT -RemoveAllRules, so this path
     * deletes exactly one rule (New-ExoRequest 'Remove-InboxRule' with
     * Identity = ruleId, anchored to the username with a MailboxObjectId
     * fallback retry). Failure returns HTTP 500 with the error text in
     * {Results}, so send() throws on the status and no 200-with-error-in-body
     * guard is needed here — unlike the spam-filter endpoints, whose failures
     * ride HTTP 200 and need guardReportedFailure().
     *
     * @return array<int|string, mixed>
     */
    public function removeMailboxRule(string $tenantFilter, string $userPrincipalName, string $ruleId, string $ruleName): array
    {
        if (trim($userPrincipalName) === '') {
            throw new CippWriteNotSentException('Mailbox owner UPN is required');
        }
        if (trim($ruleId) === '') {
            throw new CippWriteNotSentException('Mailbox rule id is required');
        }
        if (trim($ruleName) === '') {
            throw new CippWriteNotSentException('Mailbox rule name is required');
        }

        return $this->send('api/ExecRemoveMailboxRule', [
            'TenantFilter' => $tenantFilter,
            'userPrincipalName' => $userPrincipalName,
            'ruleId' => $ruleId,
            'ruleName' => $ruleName,
        ]);
    }

    /**
     * Release one quarantined message to all its recipients via CIPP's
     * ExecQuarantineManagement endpoint (Release-QuarantineMessage with
     * ReleaseToAll). Only the Release action is supported — Deny/delete is not
     * exposed. The AllowSender/SenderAddress/PolicyName keys are never sent, so
     * this call can never piggyback a content-filter allow-sender policy write;
     * tenant allow-list changes go through addTenantAllowListEntry explicitly.
     * The endpoint returns HTTP 200 even when the release fails — the only
     * failure signal is the Results text, so the body is captured and checked.
     *
     * @return array<int|string, mixed>
     */
    public function releaseQuarantineMessage(string $tenantFilter, string $identity): array
    {
        if (trim($identity) === '') {
            throw new CippWriteNotSentException('Quarantine message identity is required');
        }

        $response = $this->send('api/ExecQuarantineManagement', [
            'tenantFilter' => $tenantFilter,
            'Type' => 'Release',
            'Identity' => $identity,
        ], captureBody: true);

        $this->guardReportedFailure('api/ExecQuarantineManagement', $response['body']['Results'] ?? null);

        return ['success' => true, 'status' => $response['status']];
    }

    /**
     * Add ONE allow entry (Sender or Url) to the tenant's M365 Tenant
     * Allow/Block List via CIPP's AddTenantAllowBlockList endpoint. The
     * listMethod is pinned to Allow (block adds are a different capability) and
     * expiration is pinned to RemoveAfter — Exchange's remove-45-days-after-
     * last-use mode, the only expiration it accepts for allow entries — so a
     * NoExpiration allow can never be created through this wrapper. The
     * endpoint fans out to every tenant when given 'AllTenants' and returns
     * HTTP 200 on failure, so both are guarded here.
     *
     * @return array<int|string, mixed>
     */
    public function addTenantAllowListEntry(string $tenantFilter, string $listType, string $entry, string $notes): array
    {
        if (trim($tenantFilter) === '' || strcasecmp(trim($tenantFilter), 'AllTenants') === 0) {
            throw new CippWriteNotSentException('Tenant allow-list writes require a single resolved tenant');
        }

        if (trim($entry) === '') {
            throw new CippWriteNotSentException('Tenant allow-list entry value is required');
        }

        if (! in_array($listType, ['Sender', 'Url'], true)) {
            throw new CippWriteNotSentException("Unsupported tenant allow-list type {$listType}");
        }

        $response = $this->send('api/AddTenantAllowBlockList', [
            'tenantID' => $tenantFilter,
            'entries' => [$entry],
            'listType' => $listType,
            'notes' => $notes,
            'listMethod' => 'Allow',
            'RemoveAfter' => true,
        ], captureBody: true);

        $this->guardReportedFailure('api/AddTenantAllowBlockList', $response['body']['Results'] ?? null);

        return ['success' => true, 'status' => $response['status']];
    }

    /**
     * Verification read for the quarantine-release gate: the tenant's live
     * quarantine listing (Get-QuarantineMessage metadata rows — identity,
     * sender, recipients, subject, release status; never exported message
     * content). Uses the same credential set as the write it gates, so the
     * release tool cannot outrun its own verification.
     *
     * "Still loading" is not "no rows" — see CippQueueGuard. Today this cannot mislead
     * anyone even unguarded, because its only caller
     * (StaffCippWriteToolExecutor::verifiedQuarantineRow) turns an empty listing into a
     * REFUSED release rather than an answer, so the failure polarity is safe. But that is a
     * property of the CALLER, not of this method: the day a read here becomes something an
     * agent or operator is shown as an answer, an unguarded queue reply is a false
     * all-clear again. Guarding at the source keeps that from depending on who calls it
     * (psa-lmex, on a psa-00s5 gate finding).
     *
     * @return array<int, array<string, mixed>>
     */
    public function listMailQuarantine(string $tenantFilter): array
    {
        $body = $this->sendGet('api/ListMailQuarantine', ['tenantFilter' => $tenantFilter]);

        // Unconditional by design: sendGet() returns array<…> or [] (never a scalar), so
        // unlike the removed get() path this needs no is_array() wrapper — and must not
        // regain one. On get() a non-array body SKIPPED the guard entirely; here it cannot.
        CippQueueGuard::assertNotQueueBacked($body);

        $rows = $body['Results'] ?? [];
        if (! is_array($rows)) {
            return [];
        }

        return array_values(array_filter($rows, 'is_array'));
    }

    /**
     * Live mailbox verification read; no reporting cache or minimal projection.
     *
     * @return array<int, array<string, mixed>>
     */
    public function listMailboxes(string $tenantFilter): array
    {
        // CIPP-API Invoke-ListMailboxes.ps1, live EXO projection: UPN,
        // primarySmtpAddress, AdditionalEmailAddresses, ExternalDirectoryObjectId,
        // recipientTypeDetails. Do not request UseReportDB.
        $status = 0;
        try {
            $url = $this->endpointUrl('api/ListMailboxes');
            $options = $this->safeRequestOptions($url);
            $response = Http::timeout(60)->acceptJson()->withOptions($options)
                ->withToken($this->getToken())->get($url, ['tenantFilter' => $tenantFilter]);
            $status = $response->status();
            $body = $response->json();
            if (! $response->successful() || ! is_array($body)) {
                throw new CippClientException('Mailbox listing refused');
            }
            CippQueueGuard::assertNotQueueBacked($body);
        } catch (\Throwable $e) {
            throw new CippClientException('Mailbox listing failed (status '.$status.'; '.$e::class.')');
        }
        $rows = array_is_list($body) ? $body : ($body['Results'] ?? null);
        if (! is_array($rows) || ! array_is_list($rows)
            || count(array_filter($rows, 'is_array')) !== count($rows)
            || ! empty($body['Metadata']['nextLink'])) {
            throw new CippClientException('Mailbox listing shape refused');
        }

        return $rows;
    }

    /**
     * Queue-guarded live user listing for tenant-targeted licence verification.
     *
     * @return array<int, array<string, mixed>>
     */
    public function listUsers(string $tenantFilter): array
    {
        $body = $this->sendGet('api/ListUsers', ['tenantFilter' => $tenantFilter]);

        CippQueueGuard::assertNotQueueBacked($body);

        if (array_is_list($body)) {
            return array_values(array_filter($body, 'is_array'));
        }

        $results = $body['Results'] ?? null;

        return is_array($results) && array_is_list($results)
            ? array_values(array_filter($results, 'is_array'))
            : [];
    }

    /**
     * Verification read for the group-membership write gate: the tenant's
     * live group listing exactly as CIPP projects it. Uses the same
     * credential set as the write it gates, so the membership tool cannot
     * outrun its own verification.
     *
     * Source shape (CIPP-API Invoke-ListGroups.ps1, list view): a bare array
     * of Graph group rows (camelCase $select fields — id, displayName, mail,
     * mailEnabled, securityEnabled, groupTypes, onPremisesSyncEnabled,
     * membershipRule, …) plus the projection's computed keys (groupType,
     * calculatedGroupType, dynamicGroupBool, teamsEnabled, primDomain, SID).
     *
     * @return array<int, array<string, mixed>>
     */
    public function listGroups(string $tenantFilter): array
    {
        $body = $this->sendGet('api/ListGroups', ['tenantFilter' => $tenantFilter]);

        if (array_is_list($body)) {
            return array_values(array_filter($body, 'is_array'));
        }

        // Defensive: some CIPP endpoints wrap list payloads as {"Results": [...]}.
        $results = $body['Results'] ?? null;

        return is_array($results) && array_is_list($results)
            ? array_values(array_filter($results, 'is_array'))
            : [];
    }

    /**
     * Add ONE user to — or remove them from — ONE M365 group via CIPP's
     * EditGroup endpoint (the same endpoint the CIPP frontend's Edit Group
     * page and "Add to group" user action use; no narrower membership
     * endpoint exists). Exactly one member bucket is sent per call.
     *
     * Source shape (CIPP-API Invoke-EditGroup.ps1): groupId is the plain
     * group GUID ($UserObj.groupId.value ?? $UserObj.groupId); groupType —
     * one of the strings the ListGroups projection derives — routes the arm:
     * 'Distribution List' and 'Mail-Enabled Security' run Exchange
     * Add/Remove-DistributionGroupMember, everything else runs Graph (PATCH
     * groups/{id} members@odata.bind for add, DELETE
     * groups/{id}/members/{memberId}/$ref for remove). The type strings are
     * a closed allowlist because an uncontrolled groupType would pick the
     * routing arm. groupName is only the label CIPP uses for its log lines —
     * displayName is deliberately NEVER sent, because a displayName key
     * flips the endpoint into its property-EDIT branch. Each member entry
     * carries value (the Graph object id both Graph arms require — the
     * remove arm has NO lookup fallback) plus addedFields.userPrincipalName
     * (what the Exchange arm and the log lines read).
     *
     * The endpoint returns HTTP 200 unconditionally: failures surface only
     * as "Error - …" Results strings, and a member the endpoint silently
     * dropped produces no line at all — so the body is captured and a
     * "Success - …" marker is REQUIRED, failing closed on anything else.
     *
     * @param  string  $operation  one of add|remove
     * @return array<int|string, mixed>
     */
    public function setGroupMembership(
        string $tenantFilter,
        string $groupId,
        string $groupName,
        string $groupType,
        string $userId,
        string $userPrincipalName,
        string $operation,
    ): array {
        if (trim($groupId) === '') {
            throw new CippWriteNotSentException('Group membership group id is required');
        }
        if (trim($userId) === '') {
            throw new CippWriteNotSentException('Group membership user id is required');
        }
        if (trim($userPrincipalName) === '') {
            throw new CippWriteNotSentException('Group membership user UPN is required');
        }
        if (! in_array($operation, ['add', 'remove'], true)) {
            throw new CippWriteNotSentException("Unsupported group membership operation {$operation}");
        }
        if (! in_array($groupType, self::GROUP_MEMBERSHIP_TYPES, true)) {
            throw new CippWriteNotSentException("Unsupported group type {$groupType}");
        }

        $response = $this->send('api/EditGroup', [
            'tenantFilter' => $tenantFilter,
            'groupId' => $groupId,
            'groupType' => $groupType,
            'groupName' => $groupName,
            ($operation === 'add' ? 'AddMember' : 'RemoveMember') => [[
                'value' => $userId,
                'label' => $userPrincipalName,
                'addedFields' => ['userPrincipalName' => $userPrincipalName],
            ]],
        ], captureBody: true);

        $results = $response['body']['Results'] ?? null;
        $lines = array_values(array_filter(is_array($results) ? $results : [$results], 'is_string'));

        $hasSuccess = false;
        $failure = null;
        foreach ($lines as $line) {
            $trimmed = ltrim($line);
            if (stripos($trimmed, 'Success - ') === 0) {
                $hasSuccess = true;
            } elseif (stripos($trimmed, 'Error - ') === 0 && $failure === null) {
                $failure = $trimmed;
            }
        }

        // Unknown, not "not applied": in CIPP-API 7c756b0d Invoke-EditGroup adds
        // "Error - …" for any non-2xx Graph bulk sub-response or failed Exchange
        // cmdlet and does not say which status it was, so a server-side timeout
        // reads the same as a refusal.
        if (! $hasSuccess || $failure !== null) {
            throw new CippWriteUnconfirmedException('api/EditGroup', CippWriteUnconfirmedException::UNKNOWN, $failure);
        }

        return ['success' => true, 'status' => (int) $response['status']];
    }

    /**
     * Both spam-filter endpoints report failure inside an HTTP 200 body: a
     * Results string (quarantine) or list of strings (allow/block list) whose
     * failing entries start with "Failed". Surface that as the same exception
     * an HTTP failure raises so callers audit it instead of reporting success.
     */
    private function guardReportedFailure(string $endpoint, mixed $results): void
    {
        $messages = is_array($results) ? $results : [$results];

        foreach ($messages as $message) {
            if (is_string($message) && str_starts_with(mb_strtolower(ltrim($message)), 'failed')) {
                throw new CippClientException("CIPP write {$endpoint} reported failure: ".mb_substr($message, 0, 300));
            }
        }
    }

    /**
     * Issue ONE Intune device lifecycle action (full wipe or retire) for one
     * managed device via CIPP's ExecDeviceAction endpoint. The action arms are
     * a closed allowlist — CIPP's default arm forwards the WHOLE JSON body to
     * Graph POST /deviceManagement/managedDevices('{GUID}')/{Action}, so an
     * uncontrolled action string would be an arbitrary Graph device call.
     *
     * Source shape (CIPP-API Invoke-ExecDeviceAction.ps1 + New-CIPPDeviceAction.ps1):
     * POST api/ExecDeviceAction with tenantFilter, GUID (the Intune managedDevice
     * id), and Action. For a full wipe the data-destroying options are pinned
     * explicitly (keepUserData/keepEnrollmentData false) so Graph-side defaults
     * can never soften an approved wipe; retire takes no options, matching the
     * CIPP frontend's own Retire device action. The endpoint 500s on failure,
     * which send() converts into a CippClientException.
     *
     * @param  string  $action  one of wipe|retire
     * @return array<int|string, mixed>
     */
    public function wipeDevice(string $tenantFilter, string $deviceId, string $action): array
    {
        if (trim($deviceId) === '') {
            throw new CippWriteNotSentException('Intune device id is required');
        }

        $body = match ($action) {
            'wipe' => [
                'tenantFilter' => $tenantFilter,
                'GUID' => $deviceId,
                'Action' => 'wipe',
                'keepUserData' => false,
                'keepEnrollmentData' => false,
            ],
            'retire' => [
                'tenantFilter' => $tenantFilter,
                'GUID' => $deviceId,
                'Action' => 'retire',
            ],
            default => throw new CippWriteNotSentException("Unsupported device wipe action {$action}"),
        };

        return $this->send('api/ExecDeviceAction', $body);
    }

    /**
     * Grant one successor owner (site admin) access to one user's OneDrive via
     * CIPP's ExecSharePointPerms endpoint — the ownership-handover half of
     * offboarding. UPN is the OneDrive OWNER; the successor rides in the
     * onedriveAccessUser {value,label} autocomplete shape; RemovePermission
     * false adds. URL is deliberately omitted: CIPP resolves the OneDrive site
     * URL from Graph (/users/{UPN}/Drives) server-side, so no caller-supplied
     * URL exists anywhere in this flow.
     *
     * Source shape (CIPP-API Invoke-ExecSharePointPerms.ps1 + Set-CIPPSharePointPerms.ps1):
     * per-user CSOM failures are collected into Results and still return HTTP
     * 200, so a status check alone would report success on a failed
     * reassignment — the Results text is verified for the success marker and
     * the call fails closed otherwise. The upstream Results line (successor +
     * OneDrive URL) is then discarded; callers only see success/status.
     *
     * @return array<int|string, mixed>
     */
    public function reassignOneDriveOwnership(string $tenantFilter, string $ownerUserPrincipalName, string $successorUserPrincipalName): array
    {
        if (trim($ownerUserPrincipalName) === '') {
            throw new CippWriteNotSentException('OneDrive owner UPN is required');
        }
        if (trim($successorUserPrincipalName) === '') {
            throw new CippWriteNotSentException('OneDrive successor UPN is required');
        }

        $response = $this->send('api/ExecSharePointPerms', [
            'tenantFilter' => $tenantFilter,
            'UPN' => $ownerUserPrincipalName,
            'RemovePermission' => false,
            'onedriveAccessUser' => ['value' => $successorUserPrincipalName, 'label' => $successorUserPrincipalName],
        ], captureBody: true);

        $results = $response['body']['Results'] ?? null;
        $text = is_array($results)
            ? implode(' ', array_map(static fn (mixed $entry): string => is_scalar($entry) ? (string) $entry : (string) json_encode($entry), $results))
            : (string) $results;

        // Unknown: in CIPP-API 7c756b0d Set-CIPPSharePointPerms turns any
        // exception from its two SharePoint POSTs into "Failed to change access
        // …", including one raised after the first POST. No upstream line is
        // kept; it carries the OneDrive URL.
        if (stripos($text, 'Successfully') === false || stripos($text, 'Failed') !== false) {
            throw new CippWriteUnconfirmedException('api/ExecSharePointPerms', CippWriteUnconfirmedException::UNKNOWN);
        }

        return ['success' => true, 'status' => (int) $response['status']];
    }

    /**
     * Edit ONE existing M365 user's profile / directory attributes via CIPP's
     * EditUser endpoint — a null-safe PARTIAL update.
     *
     * Source shape (CIPP-API Invoke-EditUser.ps1 → Set-CIPPUser.ps1): POST
     * api/EditUser with a flat UserObj body; id is the Graph user OBJECT id
     * and is required (the endpoint 400s without it). Set-CIPPUser builds a
     * Graph PATCH from a fixed field list and DROPS every null/whitespace
     * value, so a field omitted here is left untouched upstream; explicit
     * blanking rides the vendor's own clearProperties whitelist instead
     * (scalars → null, businessPhones/otherMails → []), and displayName is
     * never clearable (Graph rejects it). userPrincipalName is ALWAYS
     * recomposed upstream as "{username}@{Domain}" — omitting them would ship
     * the literal UPN "@" — so both halves are pinned here to the resolved
     * person's CURRENT UPN: this wrapper cannot rename an account, and
     * mailNickname (which CIPP syncs to username on every edit, matching its
     * own form behavior) stays on the current local part. The vendor's
     * passwordProfile.forceChangePasswordNextSignIn always rides the PATCH
     * ([bool]$UserObj.MustChangePass — the hashtable survives the empty-value
     * filter); MustChangePass is deliberately never sent, so it rides false
     * exactly like CIPP's own edit form default. The password key is NEVER
     * sent — a set password would echo verbatim into the Results text — and
     * neither are the license/alias/group/copyFrom/sponsor/custom-attribute
     * action keys, which have (or will have) their own curated capabilities.
     * setManager (when given) is the CIPP autocomplete {value,label} shape
     * carrying the server-resolved manager UPN, executed upstream as Graph
     * PUT /users/{upn}/manager/$ref via Set-CIPPManager.ps1.
     *
     * The endpoint reports failure inside HTTP 200: Set-CIPPUser catches its
     * own Graph errors into Results strings ("Failed to edit user. …",
     * "Failed to set X's manager: …"), so the body is captured, any
     * Failed-prefixed line throws, and the edit's own positive marker
     * ("Success. The user has been edited.") is required — a missing marker
     * fails closed. A manager failure after a successful profile PATCH is
     * surfaced as a partial-application error telling the caller to verify
     * the user's current state in CIPP before retrying.
     *
     * @param  array<string, mixed>  $setFields  upstream-keyed UserObj fields to set
     * @param  array<int, string>  $clearProperties  upstream-keyed fields to blank
     * @return array<int|string, mixed>
     */
    public function editUser(
        string $tenantFilter,
        string $userId,
        string $userPrincipalName,
        array $setFields,
        array $clearProperties,
        ?string $managerUserPrincipalName,
    ): array {
        if (trim($userId) === '') {
            throw new CippWriteNotSentException('Target CIPP user object id is required');
        }

        $upn = trim($userPrincipalName);
        $at = strrpos($upn, '@');
        $localPart = $at === false ? '' : substr($upn, 0, $at);
        $domain = $at === false ? '' : substr($upn, $at + 1);
        if ($localPart === '' || $domain === '') {
            throw new CippWriteNotSentException('Target UPN is malformed; refresh the CIPP contact sync before editing this user.');
        }

        if ($setFields === [] && $clearProperties === [] && ($managerUserPrincipalName === null || trim($managerUserPrincipalName) === '')) {
            throw new CippWriteNotSentException('User edit requires at least one change');
        }

        $body = [
            'tenantFilter' => $tenantFilter,
            'id' => $userId,
            'username' => $localPart,
            'Domain' => $domain,
        ];

        foreach ($setFields as $key => $value) {
            $body[$key] = $value;
        }

        if ($clearProperties !== []) {
            $body['clearProperties'] = array_values($clearProperties);
        }

        if ($managerUserPrincipalName !== null && trim($managerUserPrincipalName) !== '') {
            $body['setManager'] = ['value' => $managerUserPrincipalName, 'label' => $managerUserPrincipalName];
        }

        $response = $this->send('api/EditUser', $body, captureBody: true);

        $results = $response['body']['Results'] ?? null;
        $messages = array_values(array_filter(is_array($results) ? $results : [$results], 'is_string'));

        $editConfirmed = false;
        $failure = null;
        foreach ($messages as $message) {
            if (stripos($message, 'Success. The user has been edited.') !== false) {
                $editConfirmed = true;
            }
            if ($failure === null && str_starts_with(mb_strtolower(ltrim($message)), 'failed')) {
                $failure = mb_substr($message, 0, 300);
            }
        }

        // Unknown on both arms: in CIPP-API 7c756b0d Set-CIPPUser catches any
        // exception from its Graph PATCH (a timeout included) into "Failed to
        // edit user. …", and the manager step runs after that PATCH.
        if ($failure !== null) {
            throw new CippWriteUnconfirmedException(
                'api/EditUser',
                CippWriteUnconfirmedException::UNKNOWN,
                $failure,
                confirmedPart: $editConfirmed ? 'profile edit' : null,
            );
        }

        if (! $editConfirmed) {
            throw new CippWriteUnconfirmedException('api/EditUser', CippWriteUnconfirmedException::UNKNOWN);
        }

        return ['success' => true, 'status' => (int) $response['status']];
    }

    /**
     * @param  array<int|string, mixed>  $body
     * @return array<int|string, mixed>
     */
    public function offboardingRead(string $kind, array $query = []): array
    {
        $endpoint = match ($kind) {
            'tenants' => 'api/ListTenants',
            'users' => 'api/ListUsers',
            'scheduled' => 'api/ListScheduledItems',
            'progress' => 'api/ListOffboardingProgress',
            default => throw new CippClientException('Unsupported offboarding verification read'),
        };
        $body = $this->sendGet($endpoint, $query, requireArrayBody: true);
        CippQueueGuard::assertNotQueueBacked($body);
        if (! array_is_list($body)) {
            throw new CippClientException('Offboarding requires a complete, unwrapped row list');
        }
        foreach ($body as $row) {
            if (! is_array($row) || array_is_list($row)) {
                throw new CippClientException('Offboarding verification returned an invalid row');
            }
        }

        return $body;
    }

    /** One HTTP attempt only. Admission must have committed send_intent before calling. */
    public function submitOffboardingOnce(array $body): array
    {
        $url = $this->endpointUrl('api/ExecOffboardUser');
        $options = $this->safeRequestOptions($url);
        $options['allow_redirects'] = false;
        $response = Http::timeout(60)->connectTimeout(10)->acceptJson()->asJson()
            ->withOptions($options)->withToken($this->getToken())->post($url, $body);
        if (strlen($response->body()) > 16384) {
            return ['status' => $response->status(), 'body' => null];
        }

        return ['status' => $response->status(), 'body' => $response->json()];
    }

    /** Scheduled mailbox-only capture: one attempt, no redirect/retry, bounded decoding (#499). */
    public function submitScheduledMailboxOnce(array $plan, ?callable $beforeSend = null): array
    {
        [$endpoint, $body] = \App\Services\Technician\Scheduled\MailboxPlan::wire($plan);
        $url = $this->endpointUrl($endpoint);
        $options = $this->safeRequestOptions($url);
        $options['allow_redirects'] = false;
        $request = Http::timeout(60)->connectTimeout(10)->acceptJson()->asJson()
            ->withOptions($options)->withToken($this->getToken());
        // Token acquisition and DNS work may block. Re-read AFTER those, at the send.
        if ($beforeSend !== null && ! $beforeSend()) {
            throw new \App\Services\Technician\Scheduled\ScheduledNoSend;
        }
        $response = $request->post($url, $body);

        return ['status' => $response->status(), 'body' => strlen($response->body()) <= 16384 ? $response->json() : null];
    }

    /**
     * The one write transport. Its failures split by whether the request was
     * handed to the HTTP client:
     *  - endpointUrl(), safeRequestOptions() and getToken() run first and
     *    throw CippWriteNotSentException;
     *  - anything thrown by ->post() itself (a ConnectionException on a read
     *    timeout, a reset or a refused connection) becomes
     *    CippWriteUnconfirmedException UNKNOWN with noAnswer, because CIPP may
     *    have received the request;
     *  - a failed() status becomes CippWriteHttpException.
     */
    private function send(string $endpoint, array $body, bool $captureBody = false): array
    {
        $url = $this->endpointUrl($endpoint);
        $options = $this->safeRequestOptions($url);
        $token = $this->getToken();

        try {
            $response = Http::timeout(60)
                ->acceptJson()
                ->asJson()
                ->withOptions($options)
                ->withToken($token)
                ->post($url, $body);
        } catch (\Throwable $e) {
            // The exception text can carry the request URL, so it stays on
            // $previous and is not copied into the message.
            throw new CippWriteUnconfirmedException($endpoint, CippWriteUnconfirmedException::UNKNOWN, noAnswer: true, previous: $e);
        }

        try {
            $status = $response->status();
            $failed = $response->failed();
            $decoded = $captureBody && ! $failed ? $response->json() : null;
        } catch (\Throwable $e) {
            throw new CippWriteUnconfirmedException($endpoint, CippWriteUnconfirmedException::UNKNOWN, previous: $e);
        }

        if ($failed) {
            throw new CippWriteHttpException($status);
        }

        if ($captureBody) {
            // Opt-in: only callers that read Results capture the body.
            return ['success' => true, 'status' => $status, 'body' => $decoded];
        }

        return ['success' => true, 'status' => $status];
    }

    /**
     * Curated GET with the same URL-safety, DNS-pinning, and token handling as
     * send(). Returns the decoded body, or [] when upstream answers with a
     * non-array payload — UNLESS the caller passes requireArrayBody, in which
     * case an uninterpretable body throws instead of collapsing to "no rows".
     * That opt-in exists because emptiness does not mean the same thing to
     * every caller: listUserMailboxRules' emptiness is reported to an approver
     * as "no such rule exists" (a false all-clear), while listMailQuarantine's
     * caller refuses the release when the identity is missing and so fails
     * closed on []. Private and endpoint-specific by design: it backs only
     * the curated verification reads that gate a write (listDirectoryRoles,
     * listGroups, listMailQuarantine, listUserMailboxRules) and is never
     * exposed as a generic getter.
     *
     * @param  array<string, string>  $query
     * @return array<int|string, mixed>
     */
    private function sendGet(string $endpoint, array $query, bool $requireArrayBody = false): array
    {
        $url = $this->endpointUrl($endpoint);
        $options = $this->safeRequestOptions($url);
        $token = $this->getToken();

        $response = Http::timeout(60)
            ->acceptJson()
            ->withOptions($options)
            ->withToken($token)
            ->get($url, $query);

        if ($response->failed()) {
            throw new CippClientException("CIPP read {$endpoint} failed: HTTP {$response->status()}");
        }

        $body = $response->json();

        if (! is_array($body)) {
            if ($requireArrayBody) {
                throw new CippClientException("CIPP read {$endpoint} returned an unreadable payload; the response could not be interpreted as rows.");
            }

            return [];
        }

        return $body;
    }

    private function getToken(): string
    {
        $tenantId = (string) ($this->config['tenant_id'] ?? '');
        $clientId = (string) ($this->config['client_id'] ?? '');
        $clientSecret = (string) ($this->config['client_secret'] ?? '');
        $applicationId = (string) (($this->config['application_id'] ?? null) ?: $clientId);

        if ($tenantId === '' || $clientId === '' || $clientSecret === '') {
            throw new CippWriteNotSentException('CIPP REST write client credentials are not configured');
        }

        $cacheKey = $this->tokenCacheKey($tenantId, $clientId, $applicationId);
        $cached = $this->cache->get($cacheKey);
        if ($cached) {
            return $cached;
        }

        $tokenUrl = "https://login.microsoftonline.com/{$tenantId}/oauth2/v2.0/token";

        try {
            $response = Http::asForm()
                ->timeout(15)
                ->post($tokenUrl, [
                    'grant_type' => 'client_credentials',
                    'client_id' => $clientId,
                    'client_secret' => $clientSecret,
                    'scope' => "api://{$applicationId}/.default",
                ])
                ->throw();
        } catch (RequestException $e) {
            Log::error('[CippRestWriteClient] Token request failed', ['error' => $e->getMessage()]);
            throw new CippWriteNotSentException("CIPP REST write OAuth token request failed: {$e->getMessage()}", $e->getCode(), $e);
        } catch (\Throwable $e) {
            Log::error('[CippRestWriteClient] Token request failed', ['error' => $e->getMessage()]);
            throw new CippWriteNotSentException("CIPP REST write OAuth token request failed: {$e->getMessage()}", (int) $e->getCode(), $e);
        }

        $token = $response->json('access_token');
        if (! is_string($token) || $token === '') {
            throw new CippWriteNotSentException('CIPP REST write OAuth response missing access_token');
        }

        $expiresIn = (int) ($response->json('expires_in') ?? 3600);
        $this->cache->put($cacheKey, $token, max(60, $expiresIn - 300));

        return $token;
    }

    private function tokenCacheKey(string $tenantId, string $clientId, string $applicationId): string
    {
        return self::TOKEN_CACHE_KEY.':'.sha1($tenantId.'|'.$clientId.'|'.$applicationId);
    }

    private function endpointUrl(string $endpoint): string
    {
        $apiUrl = (string) ($this->config['api_url'] ?? '');
        if ($apiUrl === '') {
            throw new CippWriteNotSentException('CIPP API URL is not configured');
        }

        return rtrim($apiUrl, '/').'/'.ltrim($endpoint, '/');
    }

    /**
     * @return array<string, mixed>
     */
    private function safeRequestOptions(string $url): array
    {
        $rejection = SafeUrlInspector::reject($url, $this->resolver);
        if ($rejection !== null) {
            throw new CippWriteNotSentException(str_replace('Tactical API URL', 'CIPP API URL', $rejection));
        }

        $parts = parse_url($url);
        $host = trim((string) ($parts['host'] ?? ''), '[]');
        $scheme = (string) ($parts['scheme'] ?? 'https');
        $port = (int) ($parts['port'] ?? ($scheme === 'https' ? 443 : 80));

        $options = ['allow_redirects' => false];
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return $options;
        }

        $resolver = $this->resolver;
        $ips = $resolver($host);
        if ($ips === false || ! is_array($ips) || $ips === []) {
            throw new CippWriteNotSentException("CIPP API host '{$host}' did not resolve (refused for safety).");
        }

        foreach ($ips as $ip) {
            if (! SafeUrlInspector::ipIsSafe($ip)) {
                throw new CippWriteNotSentException("CIPP API host '{$host}' resolved to a private or reserved address ({$ip}); refused.");
            }
        }

        $options['curl'] = [CURLOPT_RESOLVE => [$host.':'.$port.':'.implode(',', $ips)]];

        return $options;
    }
}
