<?php

namespace App\Http\Controllers;

use App\Models\Geo;
use App\Models\ServiceZone;
use App\Models\Service;
use Illuminate\Support\Facades\Log;
use Illuminate\Http\Request;
use Yajra\DataTables\DataTables;
use App\Models\ProviderZoneMapping;
use App\Models\ServiceZoneMapping;

class ServiceZoneController extends Controller
{
    public function index(Request $request)
    {
        $zones = ServiceZone::all();

        $zoneStats = $zones->map(function ($zone) {
            $providerIds = ProviderZoneMapping::where('zone_id', $zone->id)
                ->whereHas('provider', function ($query) {
                    $query->where('status', 1);
                })
                ->pluck('provider_id')
                ->unique()
                ->toArray();

            $categoryIds = Service::whereIn('provider_id', $providerIds)
                ->pluck('category_id')
                ->filter()
                ->unique()
                ->toArray();

            return [
                'zone' => $zone,
                'providers' => count($providerIds),
                'categories' => count($categoryIds),
            ];
        });

        $auth_user = auth()->user();
        $pageTitle = trans('messages.list_form_title', ['form' => trans('messages.servicezone')]);
        $filter = [
            'status' => $request->status,
        ];

        return view('servicezone.index', compact('zoneStats', 'pageTitle', 'filter', 'auth_user'));
    }

    public function index_data(DataTables $datatable, Request $request)
    {
        try {
            $query = ServiceZone::query();

            $query->orderBy('created_at', 'DESC');

            $filter = $request->filter;
            if (isset($filter) && isset($filter['column_status'])) {
                $query->where('status', $filter['column_status']);
            }

            if (auth()->check() && auth()->user()->hasAnyRole(['admin'])) {
                $query->withTrashed();
            }

            return $datatable->eloquent($query)
                ->addColumn('check', function ($row) {
                    return '<input type="checkbox" class="form-check-input select-table-row" id="datatable-row-' . $row->id . '" name="datatable_ids[]" value="' . $row->id . '" data-type="servicezone" onclick="dataTableRowCheck(' . $row->id . ',this)">';
                })
                ->editColumn('name', function ($row) {
                    if (auth()->user()->can('service zone edit')) {
                        return '<a class="btn-link btn-link-hover" href="' . route('servicezone.edit', $row->id) . '">' . e($row->name) . '</a>';
                    }
                    return e($row->name);
                })
                ->addColumn('providers', function ($row) {
                    try {
                        $providerQuery = ProviderZoneMapping::where('zone_id', $row->id)
                            ->whereHas('provider', function ($query) {
                                $query->where('status', 1);
                            });

                        $providerIds = $providerQuery->pluck('provider_id')->toArray();
                        $providerCount = count($providerIds);

                        if ($providerCount > 0) {
                            return '<a class="btn-link btn-link-hover" data-bs-toggle="tooltip" title="View Provider" href="' . route('provider.index') . '?zone_id=' . $row->id . '">' . $providerCount . '</a>';
                        }
                        return $providerCount;
                    } catch (\Exception $e) {
                        Log::error('Error getting providers for zone: ' . $row->id, [
                            'error' => $e->getMessage()
                        ]);
                        return 0;
                    }
                })
                ->addColumn('service_count', function ($row) {
                    $serviceCount = ServiceZoneMapping::where('zone_id', $row->id)
                        ->whereHas('service', function ($query) {
                            $query->where('status', 1)
                                ->where('service_request_status', 'approve');
                        })
                        ->count();

                    if ($serviceCount > 0) {
                        return '<a class="btn-link btn-link-hover" href="' . route('service.index') . '?zone_id=' . $row->id . '">' . $serviceCount . '</a>';
                    }
                    return $serviceCount;
                })
                ->editColumn('status', function ($row) {
                    $disabled = $row->trashed() ? 'disabled' : '';
                    return '<div class="custom-control custom-switch custom-switch-text custom-switch-color custom-control-inline">
                            <div class="custom-switch-inner">
                                <input type="checkbox" class="custom-control-input change_status" data-type="servicezone_status" ' . ($row->status ? "checked" : "") . ' ' . $disabled . ' value="' . $row->id . '" id="status-' . $row->id . '" data-id="' . $row->id . '">
                                <label class="custom-control-label" for="status-' . $row->id . '" data-on-label="" data-off-label=""></label>
                            </div>
                        </div>';
                })
                ->addColumn('action', function ($row) {
                    return view('servicezone.action', ['data' => $row])->render();
                })
                ->rawColumns(['check', 'name', 'status', 'action', 'providers', 'service_count'])
                ->toJson();
        } catch (\Exception $e) {
            Log::error('Error in service zone index_data: ' . $e->getMessage());
            return response()->json(['error' => 'An error occurred while fetching data'], 500);
        }
    }

    public function create(Request $request)
    {
        if (!auth()->user()->can('service zone add')) {
            return redirect()->back()->withErrors(trans('messages.demo_permission_denied'));
        }

        $id = $request->id;
        $auth_user = auth()->user();
        $servicezone = ServiceZone::find($id);
        $geos = Geo::all();

        $pageTitle = $servicezone
            ? trans('messages.update_form_title', ['form' => trans('messages.servicezone')])
            : trans('messages.add_button_form', ['form' => trans('messages.servicezone')]);

        if (!$servicezone) {
            $servicezone = new ServiceZone;
        }

        return view('servicezone.create', compact('pageTitle', 'geos', 'servicezone', 'auth_user'));
    }

    public function store(Request $request)
    {
        if (!auth()->user()->can('service zone add')) {
            if ($request->ajax()) {
                return response()->json([
                    'success' => false,
                    'message' => trans('messages.demo_permission_denied')
                ], 403);
            }
            return redirect()->back()->withErrors(trans('messages.demo_permission_denied'));
        }

        $request->validate([
            'name' => 'required|string|unique:service_zones,name,' . ($request->id ?? 'NULL') . ',id',
            'state' => 'required|string|exists:geo,state',
            'city' => [
                'required',
                'string',
                'exists:geo,city',
                function ($attribute, $value, $fail) use ($request) {
                    $state = $request->input('state');
                    if ($state && !Geo::where('state', $state)->where('city', $value)->exists()) {
                        $fail('The selected city does not belong to the selected state.');
                    }
                },
            ],
            'status' => 'required|in:0,1',
        ]);

        try {
            $data = $request->all();

            $result = ServiceZone::updateOrCreate(
                ['id' => $data['id'] ?? null],
                [
                    'name' => $data['name'],
                    'state' => $data['state'],
                    'city' => $data['city'],
                    'status' => $data['status'] ?? 1,
                ]
            );

            $message = trans('messages.update_form', ['form' => trans('messages.servicezone')]);
            if ($result->wasRecentlyCreated) {
                $message = trans('messages.save_form', ['form' => trans('messages.servicezone')]);
            }

            if ($request->ajax()) {
                return response()->json([
                    'success' => true,
                    'message' => $message
                ]);
            }

            return redirect()->route('servicezone.index')->with('success', $message);
        } catch (\Exception $e) {
            Log::error('Error storing service zone: ' . $e->getMessage());

            if ($request->ajax()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Zone name already exists or an error occurred'
                ], 500);
            }

            return redirect()->back()->withErrors(['error' => 'An error occurred while saving the service zone']);
        }
    }

    public function show($id)
    {
        if (!auth()->user()->can('service zone view')) {
            if (request()->ajax()) {
                return response()->json([
                    'success' => false,
                    'message' => trans('messages.demo_permission_denied')
                ], 403);
            }
            return redirect()->back()->withErrors(trans('messages.demo_permission_denied'));
        }

        $servicezone = ServiceZone::findOrFail($id);
        $pageTitle = trans('messages.view_form_title', ['form' => trans('messages.servicezone')]);
        $geos = Geo::all();

        return view('servicezone.show', compact('servicezone', 'pageTitle', 'geos'));
    }

    public function edit($id)
    {
        if (!auth()->user()->can('service zone edit')) {
            if (request()->ajax()) {
                return response()->json([
                    'success' => false,
                    'message' => trans('messages.demo_permission_denied')
                ], 403);
            }
            return redirect()->back()->withErrors(trans('messages.demo_permission_denied'));
        }

        $servicezone = ServiceZone::findOrFail($id);
        $geos = Geo::all();
        $pageTitle = trans('messages.update_form_title', ['form' => trans('messages.servicezone')]);
        $auth_user = auth()->user();

        return view('servicezone.create', compact('servicezone', 'geos', 'pageTitle', 'auth_user'));
    }

    public function update(Request $request, $id)
    {
        if (!auth()->user()->can('service zone edit')) {
            if ($request->ajax()) {
                return response()->json([
                    'success' => false,
                    'message' => trans('messages.demo_permission_denied')
                ], 403);
            }
            return redirect()->back()->withErrors(trans('messages.demo_permission_denied'));
        }

        $request->validate([
            'name' => 'required|string|unique:service_zones,name,' . $id . ',id',
            'state' => 'required|string|exists:geo,state',
            'city' => [
                'required',
                'string',
                'exists:geo,city',
                function ($attribute, $value, $fail) use ($request) {
                    $state = $request->input('state');
                    if ($state && !Geo::where('state', $state)->where('city', $value)->exists()) {
                        $fail('The selected city does not belong to the selected state.');
                    }
                },
            ],
            'status' => 'required|in:0,1',
        ]);

        try {
            $data = $request->all();

            $result = ServiceZone::updateOrCreate(
                ['id' => $id],
                [
                    'name' => $data['name'],
                    'state' => $data['state'],
                    'city' => $data['city'],
                    'status' => $data['status'] ?? 1,
                ]
            );

            $message = trans('messages.update_form', ['form' => trans('messages.servicezone')]);

            if ($request->ajax()) {
                return response()->json([
                    'success' => true,
                    'message' => $message
                ]);
            }

            return redirect()->route('servicezone.index')->with('success', $message);
        } catch (\Exception $e) {
            Log::error('Error updating service zone: ' . $e->getMessage());

            if ($request->ajax()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Zone name already exists or an error occurred'
                ], 500);
            }

            return redirect()->back()->withErrors(['error' => 'An error occurred while updating the service zone']);
        }
    }

    public function destroy($id)
    {
        try {
            $zone = ServiceZone::withTrashed()->findOrFail($id);

            if ($zone->trashed()) {
                $zone->forceDelete();
                $message = __('messages.permanent_deleted');
            } else {
                $zone->delete();
                $message = __('messages.deleted');
            }

            return response()->json([
                'status' => true,
                'message' => $message,
            ]);
        } catch (\Exception $e) {
            Log::error('Error deleting service zone: ' . $e->getMessage());
            return response()->json([
                'status' => false,
                'message' => 'An error occurred while deleting the service zone',
            ], 500);
        }
    }

    public function action(Request $request)
    {
        try {
            $zone = ServiceZone::withTrashed()->findOrFail($request->id);

            if ($request->type == 'restore') {
                $zone->restore();
                $message = __('messages.msg_restored', ['name' => __('messages.servicezone')]);
            } elseif ($request->type == 'status') {
                $zone->status = !$zone->status;
                $zone->save();
                $message = __('messages.status_updated');
            } elseif ($request->type == 'forcedelete') {
                $zone->forceDelete();
                $message = __('messages.msg_forcedelete', ['name' => __('messages.servicezone')]);
            } else {
                return response()->json([
                    'status' => false,
                    'message' => 'Invalid action type',
                ], 400);
            }

            return response()->json([
                'status' => true,
                'message' => $message,
            ]);
        } catch (\Exception $e) {
            Log::error('Error in service zone action: ' . $e->getMessage());
            return response()->json([
                'status' => false,
                'message' => 'An error occurred while processing the action',
            ], 500);
        }
    }

    public function bulk_action(Request $request)
    {
        try {
            $ids = explode(',', $request->rowIds);
            $actionType = $request->action_type;
            $message = 'Bulk Action Updated';

            switch ($actionType) {
                case 'change-status':
                    ServiceZone::whereIn('id', $ids)->update(['status' => $request->status]);
                    $message = 'Bulk Service Zone Status Updated';
                    break;

                case 'delete':
                    ServiceZone::whereIn('id', $ids)->delete();
                    $message = 'Bulk Service Zone Deleted';
                    break;

                case 'restore':
                    ServiceZone::whereIn('id', $ids)->restore();
                    $message = 'Bulk Service Zone Restored';
                    break;

                case 'permanently-delete':
                    ServiceZone::whereIn('id', $ids)->forceDelete();
                    $message = 'Bulk Service Zone Permanently Deleted';
                    break;

                default:
                    return response()->json(['status' => false, 'message' => 'Action Invalid']);
            }

            return response()->json(['status' => true, 'message' => $message]);
        } catch (\Exception $e) {
            Log::error('Error in bulk action: ' . $e->getMessage());
            return response()->json([
                'status' => false,
                'message' => 'An error occurred while processing the bulk action',
            ], 500);
        }
    }
}