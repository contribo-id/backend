<?php

namespace App\Http\Controllers\Account;

use Illuminate\Http\Request;

class NotificationController
{
    public function index(Request $request)
    {
        $page = $request->user()->notifications()->paginate(20);

        return [
            'data' => collect($page->items())->map(fn ($n) => [
                'id' => $n->id,
                ...$n->data,
                'read_at' => $n->read_at,
                'created_at' => $n->created_at,
            ]),
            'meta' => [
                'current_page' => $page->currentPage(),
                'total' => $page->total(),
                'unread' => $request->user()->unreadNotifications()->count(),
            ],
        ];
    }

    public function read(Request $request, string $notification)
    {
        // Dicari lewat relasi user, jadi notifikasi orang lain menghasilkan 404.
        $request->user()->notifications()->findOrFail($notification)->markAsRead();

        return response()->noContent();
    }

    public function readAll(Request $request)
    {
        $request->user()->unreadNotifications()->update(['read_at' => now()]);

        return response()->noContent();
    }
}
