<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\ChangeUserEmail;
use App\Actions\DeleteAccount;
use App\Http\Controllers\Controller;
use App\Http\Requests\UpdateProfileRequest;
use App\Http\Resources\UserResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class ProfileController extends Controller
{
    public function show(Request $request): UserResource
    {
        return new UserResource($this->currentUser($request));
    }

    public function update(UpdateProfileRequest $request, ChangeUserEmail $changeUserEmail): UserResource
    {
        $this->denyForDemo($request);

        $data = $request->validated();

        if (array_key_exists('email', $data)) {
            $changeUserEmail->execute($this->currentUser($request), $data['email']);
            unset($data['email']);
        }

        $this->currentUser($request)->update($data);

        return new UserResource($this->currentUser($request)->fresh());
    }

    public function destroy(Request $request, DeleteAccount $deleteAccount): JsonResponse
    {
        $this->denyForDemo($request);

        $user = $this->currentUser($request);

        $deleteAccount->execute($user);

        return response()->json(['message' => __('profile.account_deleted')]);
    }

    private function denyForDemo(Request $request): void
    {
        abort_if($this->currentUser($request)->isDemo(), Response::HTTP_FORBIDDEN, __('settings.demo_locked'));
    }
}
