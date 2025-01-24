<?php

namespace App\Http\Controllers\Api;

use App\Models\Asset;
use Illuminate\Http\Request;
use App\Models\Project;
use App\Http\Controllers\Controller;
use App\Http\Controllers\AssetController as InternalAsset;
use App\Http\Resources\AssetResource;

class AssetController extends Controller
{
    /**
     * List project assets
     * GET /api/files
     */
    public function index(Request $request)
    {
        $this->ensureAbility('read');
        $project = $request->attributes->get('project');

        $query = Asset::where('project_id', $project->id)->with('metadata');

        // Optional search and filters similar to internal controller but simplified
        if ($search = $request->query('search')) {
            $query->where(function($q) use ($search){
                $q->where('filename','like',"%{$search}%")
                  ->orWhere('original_filename','like',"%{$search}%")
                  ->orWhere('mime_type','like',"%{$search}%");
            });
        }

        if ($type = $request->query('type')) {
            $map = [
                'image' => ['jpg','jpeg','png','gif','webp','svg','bmp'],
                'video' => ['mp4','webm','ogg','mov','avi','wmv','flv'],
                'audio' => ['mp3','wav','ogg','aac','flac'],
                'document' => ['pdf','doc','docx','xls','xlsx','ppt','pptx','txt'],
            ];
            if(isset($map[$type])) $query->whereIn('extension',$map[$type]);
        }

        $query->orderBy('created_at','desc');

        if($paginate = (int) $request->query('paginate')){
            $assets = $query->paginate($paginate)->appends($request->query());
            return AssetResource::collection($assets);
        }

        $assets = $query->get();
        return AssetResource::collection($assets);
    }

    /**
     * Get single asset by id or uuid
     * GET /api/files/{identifier}
     */
    public function show(Request $request, string $identifier)
    {
        $this->ensureAbility('read');
        $project = $request->attributes->get('project');
        $asset   = $this->resolveAsset($project, $identifier);
        if (!$asset) return response()->json(['error'=>'Asset not found'],404);
        $asset->load('metadata');
        return new \App\Http\Resources\AssetResource($asset);
    }

    /**
     * Get asset by original filename
     * GET /api/files/name/{filename}
     */
    public function showByName(Request $request, string $filename)
    {
        $this->ensureAbility('read');
        $project = $request->attributes->get('project');
        $asset = Asset::where('project_id',$project->id)->where('original_filename',$filename)->first();
        if(!$asset) return response()->json(['error'=>'Asset not found'],404);
        $asset->load('metadata');
        return new \App\Http\Resources\AssetResource($asset);
    }

    /**
     * Upload new asset
     * POST /api/files (multipart form field "file")
     */
    public function store(Request $request)
    {
        $this->ensureAbility('create');
        $project = $request->attributes->get('project');
        // Delegate to internal controller upload method
        return app(InternalAsset::class)->upload($project, $request);
    }

    /**
     * Delete asset (soft delete)
     * DELETE /api/files/{identifier}?force=1
     */
    public function destroy(Request $request, string $identifier)
    {
        $this->ensureAbility('delete');
        $project = $request->attributes->get('project');
        $asset = $this->resolveAsset($project,$identifier, true);
        if(!$asset) return response()->json(['error'=>'Asset not found'],404);
        if($request->boolean('force')){
            $asset->forceDelete();
            return response()->json(['success'=>true,'message'=>'Asset permanently deleted']);
        }
        return app(InternalAsset::class)->apiDestroy($project,$asset);
    }

    /* ------------------------------------------------------------- */

    private function ensureAbility(string $ability)
    {
        if(!auth('sanctum')->user() || !auth('sanctum')->user()->tokenCan($ability)){
            abort(response()->json(['message'=>'API token doesn\'t have the right abilities!'],403));
        }
    }

    private function resolveAsset(Project $project, string $identifier, bool $withTrashed=false): ?Asset
    {
        $query = Asset::query();
        if($withTrashed) $query->withTrashed();
        $query->where('project_id',$project->id)
              ->where(function($q) use($identifier){
                  if(is_numeric($identifier)) $q->where('id',$identifier);
                  else $q->where('uuid',$identifier);
              });
        return $query->first();
    }
} 