<?php

namespace App\Http\Controllers;

use App\Http\Resources\PostSummaryResource;
use App\Http\Resources\UserResource;
use App\Models\Post;
use App\Models\User;
use Illuminate\Http\Request;

class McpContentController extends Controller
{
    public function posts()
    {
        return PostSummaryResource::collection(Post::orderByDesc('date')->orderByDesc('id')->paginate(20));
    }

    public function storePost(Request $request, PostController $posts)
    {
        $request->mergeIfMissing(['draft' => true]);
        return $posts->store($request);
    }

    public function users()
    {
        return UserResource::collection(User::orderBy('id')->paginate(20));
    }

    public function user(User $user): UserResource
    {
        return new UserResource($user);
    }

    public function updateUser(Request $request, User $user): UserResource
    {
        $attributes = $request->validate(['name' => ['required', 'string', 'max:255'], 'email' => ['prohibited'], 'password' => ['prohibited'], 'is_admin' => ['prohibited'], 'role' => ['prohibited']]);
        $user->update($attributes);
        return new UserResource($user);
    }
}
