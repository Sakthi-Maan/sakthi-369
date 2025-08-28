<?php
public function store(Request $request)
{
    try {
        // --- keep your timezone logic
        $sitesetup = Setting::where('type', 'site-setup')->where('key', 'site-setup')->first();
        $admin = $sitesetup ? json_decode($sitesetup->value) : null;
        date_default_timezone_set($admin->time_zone ?? 'UTC');

        $data = $request->all();

        // --- DO NOT map booking_address_id -> zone_id (this caused bad FKs)
        // $serviceZone = ServiceZone::all();
        // if ($serviceZone->count() > 0) {
        //     $data['zone_id'] = $data['booking_address_id'] ?? null; // ❌ removed
        // }

        $data['tax'] = null;

        if (empty($request->id)) {
            $data['status'] = !empty($data['status']) ? $data['status'] : 'pending';
        }

        if (isset($data['booking_slot'])) {
            $date = $request->filled('date') ? date('Y-m-d', strtotime($request->date)) : date('Y-m-d');
            $time = date('H:i:s', strtotime($data['booking_slot']));
            $data['date'] = $date . ' ' . $time;
        } else {
            $data['date'] = $request->filled('date')
                ? date('Y-m-d H:i:s', strtotime($request->date))
                : date('Y-m-d H:i:s');
        }

        // --- service & provider resolution (fail fast if service missing)
        $service = Service::find($data['service_id'] ?? null);
        if (!$service) {
            return $this->respondError($request, 422, 'Invalid service.');
        }
        $data['provider_id'] = !empty($data['provider_id']) ? $data['provider_id'] : $service->provider_id;

        // --- encode tax if provided
        if ($request->has('tax') && $request->tax !== null) {
            $data['tax'] = json_encode($request->tax);
        }

        // --- coupon validation (unchanged logic, but guarded)
        if (!empty($request->coupon_id)) {
            $coupons = Coupon::with('serviceAdded')
                ->where('code', $request->coupon_id)
                ->where('expire_date', '>', date('Y-m-d H:i'))
                ->where('status', 1)
                ->whereHas('serviceAdded', function ($q) use ($service) {
                    $q->where('service_id', $service->id);
                })
                ->first();

            if ($coupons == null) {
                return $this->respondError($request, 406, __('messages.invalid_coupon_code'));
            }

            $discountAmount = $coupons->discount_type === 'fixed'
                ? $coupons->discount
                : ($service->price * $coupons->discount) / 100;

            if ($discountAmount >= $service->price) {
                return $this->respondError($request, 406, __('messages.invalid_coupon_code'));
            }

            $data['coupon_id'] = $coupons->id;
        } else {
            // ensure we don't try to save raw code strings
            unset($data['coupon_id']);
        }

        // --- ADDRESS SAFETY NET (core fix for FK 1452)
        // If booking_address_id is missing/invalid:
        //   - if free-text address exists, create a mapping for this provider and use it
        //   - else set booking_address_id to null (column is nullable)
        $addrId = $request->input('booking_address_id');
        if ($addrId) {
            $exists = ProviderAddressMapping::where('id', $addrId)->exists();
            if (!$exists) {
                if ($request->filled('address')) {
                    $pam = ProviderAddressMapping::create([
                        'provider_id' => $data['provider_id'],
                        'address'     => $request->address,
                        'latitude'    => $request->input('latitude'),
                        'longitude'   => $request->input('longitude'),
                        'status'      => 1,
                    ]);
                    $data['booking_address_id'] = $pam->id;
                } else {
                    $data['booking_address_id'] = null;
                }
            }
        } else {
            if ($request->filled('address')) {
                $pam = ProviderAddressMapping::create([
                    'provider_id' => $data['provider_id'],
                    'address'     => $request->address,
                    'latitude'    => $request->input('latitude'),
                    'longitude'   => $request->input('longitude'),
                    'status'      => 1,
                ]);
                $data['booking_address_id'] = $pam->id;
            } else {
                $data['booking_address_id'] = null;
            }
        }

        // optional: ensure provider exists
        $user = User::where('id', $data['provider_id'])->with('providertype')->first();
        if (!$user) {
            return $this->respondError($request, 422, 'Invalid provider.');
        }

        // --- TRANSACTION: all-or-nothing
        $result = \DB::transaction(function () use ($request, $data) {

            $booking = Booking::updateOrCreate(['id' => $request->id], $data);

            if (!empty($data['coupon_id'])) {
                $c = Coupon::find($data['coupon_id']);
                if ($c) {
                    $booking->couponAdded()->create([
                        'booking_id'    => $booking->id,
                        'code'          => $c->code,
                        'discount'      => $c->discount,
                        'discount_type' => $c->discount_type,
                    ]);
                }
            }

            // snapshot address only when service zones feature is OFF (kept from your logic)
            if (ServiceZone::count() == 0 && !empty($booking->booking_address_id)) {
                if ($map = ProviderAddressMapping::find($booking->booking_address_id)) {
                    $booking->addressAdded()->create([
                        'booking_id' => $booking->id,
                        'address'    => $map->address,
                        'latitude'   => $map->latitude,
                        'longitude'  => $map->longitude,
                    ]);
                }
            }

            if ($request->has('service_addon_id') && is_array($request->service_addon_id)) {
                foreach ($request->service_addon_id as $sid) {
                    if ($sa = ServiceAddon::find($sid)) {
                        $booking->bookingAddonService()->create([
                            'booking_id'       => $booking->id,
                            'service_addon_id' => $sa->id,
                            'name'             => $sa->name,
                            'price'            => $sa->price,
                        ]);
                    }
                }
            }

            if ($request->has('booking_package') && !empty($request->booking_package)) {
                $bp = $data['booking_package'];
                $payload = [
                    'booking_id'         => $booking->id,
                    'service_package_id' => $bp['id'] ?? null,
                    'provider_id'        => $data['provider_id'],
                    'name'               => $bp['name'] ?? null,
                    'is_featured'        => $bp['is_featured'] ?? 0,
                    'package_type'       => $bp['package_type'] ?? null,
                    'price'              => $bp['price'] ?? 0,
                ];
                foreach (['start_at','end_at','subcategory_id','category_id'] as $k) {
                    if (!empty($bp[$k])) $payload[$k] = $bp[$k];
                }
                if (!empty($bp['service_id'])) {
                    $services = [];
                    foreach (explode(',', $bp['service_id']) as $sid) {
                        $svc = Service::find(trim($sid));
                        if ($svc) $services[] = ['service_id' => $svc->id, 'price' => $svc->price];
                    }
                    $payload['services'] = json_encode($services);
                }
                $booking->bookingPackage()->create($payload);
            }

            if (!empty($data['type']) && $data['type'] === 'user_post_job' && !empty($data['post_request_id'])) {
                if ($post = PostJobRequest::find($data['post_request_id'])) {
                    $post->date = $request->filled('date')
                        ? date('Y-m-d H:i:s', strtotime($request->date))
                        : date('Y-m-d H:i:s');
                    $post->save();
                }
            }

            return $booking;
        });

        // notify (outside txn)
        $this->sendNotification([
            'activity_type' => 'add_booking',
            'booking_id'    => $result->id,
            'booking'       => $result,
        ]);

        $message = $result->wasRecentlyCreated
            ? __('messages.save_form', ['form' => __('messages.booking')])
            : __('messages.update_form', ['form' => __('messages.booking')]);

        if ($request->is('api/*')) {
            return comman_custom_response([
                'message'    => $message,
                'booking_id' => $result->id
            ]);
        }
        return redirect(route('booking.index'))->withSuccess($message);

    } catch (\Throwable $e) {
        \Log::error('BOOKING_STORE_FAILED', [
            'msg'   => $e->getMessage(),
            'trace' => $e->getTraceAsString(),
            'req'   => $request->all(),
        ]);
        return $this->respondError($request, 500, 'Could not save booking. Please try again.');
    }
}

private function respondError(Request $request, int $code, string $message)
{
    if ($request->is('api/*')) {
        return response()->json(['message' => $message], $code);
    }
    return back()->withErrors(['error' => $message])->withInput();
}
