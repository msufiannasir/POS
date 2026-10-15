<?php

namespace App\Http\Controllers;

use App\Models\Brand;
use App\utils\helpers;
use Carbon\Carbon;
use DB;
use Illuminate\Http\Request;
use Intervention\Image\ImageManagerStatic as Image;

class BrandsController extends Controller
{

    //------------ GET ALL Brands -----------\\

    public function index(Request $request)
    {
        $this->authorizeForUser($request->user('api'), 'view', Brand::class);
        // How many items do you want to display.
        $perPage = $request->limit;
        $pageStart = \Request::get('page', 1);
        // Start displaying items from this number;
        $offSet = ($pageStart * $perPage) - $perPage;
        $order = \App\Support\Sort::field($request->SortField);
        $dir = \App\Support\Sort::dir($request->SortType);
        $helpers = new helpers();

        $brands = Brand::where('deleted_at', '=', null)

        // Search With Multiple Param
            ->where(function ($query) use ($request) {
                return $query->when($request->filled('search'), function ($query) use ($request) {
                    return $query->where('name', 'LIKE', "%{$request->search}%")
                        ->orWhere('description', 'LIKE', "%{$request->search}%");
                });
            });
        $totalRows = $brands->count();
        if($perPage == "-1"){
            $perPage = $totalRows;
        }
        $brands = $brands->offset($offSet)
            ->limit($perPage)
            ->orderBy($order, $dir)
            ->with('categories')
            ->get();

        return response()->json([
            'brands' => $brands,
            'totalRows' => $totalRows,
        ]);

    }

    //---------------- STORE NEW Brand -------------\\

    public function store(Request $request)
    {
        $this->authorizeForUser($request->user('api'), 'create', Brand::class);

        request()->validate([
            'name' => 'required',
        ]);

        $brandId = null; $brandCompany = null; $brandName = null;

        \DB::transaction(function () use ($request, &$brandId, &$brandCompany, &$brandName) {

            if ($request->hasFile('image')) {

                $image = $request->file('image');
                $filename = \App\Support\Tenant::assetName($image->getClientOriginalName());

                $image_resize = Image::make($image->getRealPath());
                $image_resize->resize(200, 200);
                $image_resize->save(public_path('/images/brands/' . $filename));

            } else {
                $filename = 'no-image.png';
            }

            $Brand = new Brand;

            $Brand->name = $request['name'];
            $Brand->description = $request['description'];
            $Brand->image = $filename;
            
            // Handle single category_id for backward compatibility
            if (is_array($request['category_id']) && count($request['category_id']) > 0) {
                $Brand->category_id = $request['category_id'][0];
            } elseif (!is_array($request['category_id'])) {
                $Brand->category_id = $request['category_id'];
            }
            
            $Brand->save();
            $brandId = $Brand->id; $brandCompany = $Brand->company_id; $brandName = $Brand->name;

            // Sync multiple categories if provided
            if ($request->has('category_id') && is_array($request['category_id'])) {
                $Brand->categories()->sync($request['category_id']);
            } elseif ($request->has('category_id') && $request['category_id']) {
                $Brand->categories()->sync([$request['category_id']]);
            }

        }, 10);

        // DESKTOP→CLOUD: queue this new brand (offline/sync_ops → OfflineEntities 'brand'; by name).
        if ($brandId && \App\Models\SyncOutbox::captureEnabled()) {
            \App\Models\SyncOutbox::record('brand', $request->except(['image']), $brandCompany, $brandId, $brandName);
        }

        return response()->json(['success' => true]);

    }

     //------------ function show -----------\\

     public function show($id){
        //
    
    }

    //------------ function create -----------\\

     public function create(Request $request){
        $this->authorizeForUser($request->user('api'), 'create', Brand::class);
        
        $categories = \App\Models\Category::where('deleted_at', null)->get(['id', 'name']);
        
        return response()->json([
            'categories' => $categories,
        ]);
    }

     //---------------- UPDATE Brand -------------\\

     public function update(Request $request, $id)
     {
 
         $this->authorizeForUser($request->user('api'), 'update', Brand::class);
 
         request()->validate([
             'name' => 'required',
         ]);
         \DB::transaction(function () use ($request, $id) {
             $Brand = Brand::findOrFail($id);
             $currentImage = $Brand->image;
 
             if ($currentImage && $request->hasFile('image') && $request->image != $currentImage) {
                 $image = $request->file('image');
                 $path = public_path() . '/images/brands';
                 $filename = \App\Support\Tenant::assetName($image->getClientOriginalName());
 
                 $image_resize = Image::make($image->getRealPath());
                 $image_resize->resize(200, 200);
                 $image_resize->save(public_path('/images/brands/' . $filename));
 
                 $BrandImage = $path . '/' . $currentImage;
                 if (file_exists($BrandImage)) {
                     if ($currentImage != 'no-image.png') {
                         @unlink($BrandImage);
                     }
                 }
             } else if (!$currentImage && $request->hasFile('image') && $request->image !='null'){
                 $image = $request->file('image');
                 $path = public_path() . '/images/brands';
                 $filename = \App\Support\Tenant::assetName($image->getClientOriginalName());
 
                 $image_resize = Image::make($image->getRealPath());
                 $image_resize->resize(200, 200);
                 $image_resize->save(public_path('/images/brands/' . $filename));
             }
 
            else {
                $filename = $currentImage?$currentImage:'no-image.png';
            }

            // Handle single category_id for backward compatibility
            $categoryId = null;
            if (is_array($request['category_id']) && count($request['category_id']) > 0) {
                $categoryId = $request['category_id'][0];
            } elseif (!is_array($request['category_id'])) {
                $categoryId = $request['category_id'];
            }

           Brand::whereId($id)->update([
               'name' => $request['name'],
               'description' => $request['description'],
               'image' => $filename,
               'category_id' => $categoryId,
           ]);
           
           // Sync multiple categories if provided
           $Brand = Brand::find($id);
           if ($request->has('category_id') && is_array($request['category_id'])) {
               $Brand->categories()->sync($request['category_id']);
           } elseif ($request->has('category_id') && $request['category_id']) {
               $Brand->categories()->sync([$request['category_id']]);
           } else {
               $Brand->categories()->sync([]);
           }

         }, 10);

        // DESKTOP→CLOUD: queue this edit as an 'update' op; sync_ops resolves the target by name.
        if (\App\Models\SyncOutbox::captureEnabled()) {
            \App\Models\SyncOutbox::record('brand', $request->except(['image']), optional($request->user('api'))->company_id, $id, $request['name'], 'update');
        }

        return response()->json(['success' => true]);
     }

    //------------ Delete Brand -----------\\

    public function destroy(Request $request, $id)
    {
        $this->authorizeForUser($request->user('api'), 'delete', Brand::class);

        Brand::whereId($id)->update([
            'deleted_at' => Carbon::now(),
        ]);
        \App\Models\SyncOutbox::captureDelete('brand', $id); // DESKTOP→CLOUD soft-delete
        return response()->json(['success' => true]);
    }

    //-------------- Delete by selection  ---------------\\

    public function delete_by_selection(Request $request)
    {

        $this->authorizeForUser($request->user('api'), 'delete', Brand::class);

        $selectedIds = $request->selectedIds;
        foreach ($selectedIds as $brand_id) {
            Brand::whereId($brand_id)->update([
                'deleted_at' => Carbon::now(),
            ]);
        }
        return response()->json(['success' => true]);

    }

}
