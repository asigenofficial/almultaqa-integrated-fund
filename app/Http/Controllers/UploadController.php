<?php

namespace App\Http\Controllers;

use App\Services\SharedAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

class UploadController extends Controller
{
    public function __construct(private SharedAccess $access) {}

    public function store(Request $request): JsonResponse
    {
        $this->access->global($request->user());
        $this->access->require($request->user(), 'news.media_upload', 'cms.manage', 'donations.manage');
        $data = $request->validate(['file' => 'required|image|mimes:jpg,jpeg,png,webp|extensions:jpg,jpeg,png,webp|max:5120']);
        $file = $data['file'];
        $key = Str::random(32).'.'.$file->extension();
        $stmt = DB::connection()->getPdo()->prepare('INSERT INTO media_files (file_key, original_name, mime_type, size_bytes, is_private, storage_path, data, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
        $values = [$key, basename($file->getClientOriginalName()), $file->getMimeType(), $file->getSize(), 0, 'public:'.$key];
        foreach ($values as $i => $value) {
            $stmt->bindValue($i + 1, $value, is_int($value) ? \PDO::PARAM_INT : \PDO::PARAM_STR);
        }
        $stmt->bindValue(7, file_get_contents($file->getRealPath()), \PDO::PARAM_LOB);
        $stmt->bindValue(8, now('UTC')->format('Y-m-d H:i:s'));
        $stmt->execute();

        return response()->json(['url' => '/api/media/'.$key], 201);
    }

    public function publicImage(string $filename): Response
    {
        abort_unless(preg_match('/^[A-Za-z0-9]+\\.(jpg|jpeg|png|webp)$/', $filename), 404);
        $row = DB::table('media_files')->where('file_key', $filename)->where('is_private', 0)->first();
        abort_unless($row && in_array($row->mime_type, ['image/jpeg', 'image/png', 'image/webp'], true), 404);
        $bytes = is_resource($row->data) ? stream_get_contents($row->data) : (string) $row->data;

        return response($bytes, 200, ['Content-Type' => $row->mime_type, 'X-Content-Type-Options' => 'nosniff', 'Content-Security-Policy' => "default-src 'none'; sandbox", 'Cache-Control' => 'public, max-age=86400']);
    }
}
