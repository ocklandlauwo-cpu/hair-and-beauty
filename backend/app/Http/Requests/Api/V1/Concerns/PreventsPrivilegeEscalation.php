<?php

namespace App\Http\Requests\Api\V1\Concerns;

use App\Models\Role;
use App\Models\User;
use App\Support\Permissions;
use Illuminate\Http\Exceptions\HttpResponseException;

/**
 * No escalation through user management: the actor must hold every permission of the user they
 * change (as it is now) and of the role the user would get. Refused with 403 permission_denied,
 * naming the first key the actor lacks. The built-in Administrator holds every key and always passes.
 */
trait PreventsPrivilegeEscalation
{
    /** The actor must hold every key of $target's current permissions. */
    protected function assertCoversUser(User $target): void
    {
        $this->assertCoversKeys(Permissions::for($target));
    }

    /** The actor must hold every key a user of base role $base would get (its built-in role). */
    protected function assertCoversBase(mixed $base): void
    {
        // An unknown base fails validation (422) after authorization.
        if (! is_string($base) || ! in_array($base, Role::BASE_ROLES, true)) {
            return;
        }

        $this->assertCoversKeys(Permissions::forBuiltinBase((int) $this->user()->business_id, $base));
    }

    /** @param  list<string>  $keys */
    private function assertCoversKeys(array $keys): void
    {
        $missing = Permissions::missing($this->user(), $keys);

        if ($missing !== []) {
            throw new HttpResponseException(Permissions::deniedResponse($missing[0]));
        }
    }
}
