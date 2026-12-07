<?php

namespace Tests\Feature\Tags;

use App\Enums\PersonType;
use App\Enums\UserRole;
use App\Models\Asset;
use App\Models\Client;
use App\Models\Person;
use App\Models\Tag;
use App\Models\User;
use App\Services\TagService;

/**
 * Synthetic records for the tag web tests. Every name and address is invented.
 */
trait TagWebFixtures
{
    protected function user(?UserRole $role): User
    {
        return User::factory()->create(['role' => $role ?? UserRole::Admin, 'is_active' => true]);
    }

    /** @return array<string, UserRole> */
    public static function roles(): array
    {
        return [
            'admin' => UserRole::Admin,
            'tech' => UserRole::Tech,
            'billing' => UserRole::Billing,
            'contractor' => UserRole::Contractor,
        ];
    }

    protected function makeClient(string $name = 'Synthetic Client Co'): Client
    {
        return Client::create(['name' => $name]);
    }

    protected function makePerson(Client $client, string $first = 'Sample', string $last = 'Person'): Person
    {
        return Person::create([
            'client_id' => $client->id,
            'person_type' => PersonType::User,
            'first_name' => $first,
            'last_name' => $last,
            'email' => strtolower($first.'.'.$last).'-'.uniqid().'@example.test',
            'is_active' => true,
        ]);
    }

    protected function makeAsset(Client $client, string $hostname = 'SYN-HOST-01'): Asset
    {
        return Asset::factory()->create(['client_id' => $client->id, 'hostname' => $hostname, 'name' => $hostname]);
    }

    protected function makeTag(string $name, array $overrides = []): Tag
    {
        return Tag::create(array_merge(['name' => $name], $overrides));
    }

    protected function link($entity, Tag ...$tags): void
    {
        foreach ($tags as $tag) {
            app(TagService::class)->attach($entity, $tag, null, 'system');
        }
    }
}
