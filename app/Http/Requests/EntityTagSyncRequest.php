<?php

namespace App\Http\Requests;

use App\Enums\UserRole;
use Illuminate\Foundation\Http\FormRequest;
use LogicException;

/**
 * Setting the tags on a person, client or asset (POST /people/{person}/tags,
 * /clients/{client}/tags, /assets/{asset}/tags).
 *
 * Who may do it: an Admin or a Tech, and only where that user may also update
 * the record. authorize() checks the role first, then asks the record's own
 * update request (PersonUpdateRequest, ClientUpdateRequest, AssetUpdateRequest),
 * and the routes sit in the same middleware group as the record's update route.
 * Billing and Contractor users may update a record but not set its tags.
 */
class EntityTagSyncRequest extends FormRequest
{
    /** Route name => the update request whose authorize() decides this one. */
    public const UPDATE_REQUESTS = [
        'people.tags.sync' => PersonUpdateRequest::class,
        'clients.tags.sync' => ClientUpdateRequest::class,
        'assets.tags.sync' => AssetUpdateRequest::class,
    ];

    /** The roles that may set tags on a record. */
    public const SYNC_ROLES = [UserRole::Admin, UserRole::Tech];

    public function authorize(): bool
    {
        if (! ($this->user()?->hasRole(...self::SYNC_ROLES) ?? false)) {
            return false;
        }

        $delegate = $this->updateRequestClass()::createFrom($this);
        $delegate->setContainer($this->container);

        return (bool) $this->container->call([$delegate, 'authorize']);
    }

    public function rules(): array
    {
        return [
            'tags' => ['nullable', 'array'],
            'tags.*' => ['integer'],
            'q' => ['nullable', 'string', 'max:255'],
            'create' => ['nullable', 'boolean'],
        ];
    }

    /** @return class-string<FormRequest> */
    protected function updateRequestClass(): string
    {
        $name = $this->route()?->getName();
        if (! isset(self::UPDATE_REQUESTS[$name])) {
            throw new LogicException('No update request is mapped for route '.($name ?? '(unnamed)').'.');
        }

        return self::UPDATE_REQUESTS[$name];
    }
}
