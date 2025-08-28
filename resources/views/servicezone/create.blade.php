<x-master-layout>
    <head>
        <script src="https://code.jquery.com/jquery-3.6.0.min.js"></script>
        <script type="text/javascript" src="https://cdn.datatables.net/1.11.3/js/jquery.dataTables.min.js"></script>
    </head>

    <div class="container-fluid">
        <div class="row">
            <div class="col-lg-12">
                <div class="card card-block card-stretch">
                    <div class="card-body p-0">
                        <div class="d-flex justify-content-between align-items-center p-3 flex-wrap gap-3">
                            <h5 class="fw-bold">{{ __('messages.service_zone_configuration') }}</h5>
                            <a href="{{ route('servicezone.index') }}" class="float-end btn btn-sm btn-primary">
                                <i class="fa fa-angle-double-left"></i> {{ __('messages.back') }}
                            </a>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        {{-- Info card (optional – updated text without map) --}}
        <div class="card">
            <div class="card-body">
                <h5 class="fw-bold mb-3">{{ __('messages.guidelines_to_create_zone') }}</h5>
                <p class="mb-0">
                    <strong class="text-primary">{{ __('messages.Step_1') }}</strong>
                    Select the <strong>State</strong> and <strong>City</strong> for your service zone.
                </p>
                <p class="mb-0">
                    <strong class="text-primary">{{ __('messages.Step_2') }}</strong>
                    Give the zone a clear <strong>name</strong> (e.g., “Pune Urban Zone”).
                </p>
                <p>
                    <strong class="text-primary">{{ __('messages.Step_3') }}</strong>
                    Set the <strong>Status</strong> and click <strong>Save</strong>.
                </p>
            </div>
        </div>

        <!-- Form Card -->
        <div class="card">
            <div class="card-body">
                <div class="container">
                    <h2 class="mb-4">{{ $pageTitle }}</h2>

                    <form method="POST" action="{{ route('servicezone.store') }}" id="servicezone" data-toggle="validator">
                        @csrf
                        @if(isset($servicezone->id))
                            <input type="hidden" name="id" value="{{ $servicezone->id }}">
                        @endif

                        {{-- Zone Name --}}
                        <div class="form-group mb-3">
                            <label for="zone_name">{{ __('messages.zone_name') }} <span class="text-danger">*</span></label>
                            <input
                                type="text"
                                name="name"
                                id="zone_name"
                                class="form-control"
                                placeholder="{{ __('messages.enter_zone_name') }}"
                                value="{{ $servicezone->name ?? old('name') }}"
                                required
                            >
                            <small class="help-block with-errors text-danger"></small>
                        </div>

                        {{-- State and City --}}
                        <div class="row">
                            <div class="col-md-6">
                                <div class="form-group mb-3">
                                    <label for="stateSelect">State <span class="text-danger">*</span></label>
                                    <select id="stateSelect" name="state" class="form-control" required>
                                        <option value="" disabled selected>Select a state</option>
                                        @foreach($geos->pluck('state')->unique()->sort() as $state)
                                            <option value="{{ $state }}" {{ ($servicezone->state ?? old('state')) == $state ? 'selected' : '' }}>
                                                {{ $state }}
                                            </option>
                                        @endforeach
                                    </select>
                                    <small class="help-block with-errors text-danger"></small>
                                </div>
                            </div>
                            <div class="col-md-6">
                                <div class="form-group mb-3">
                                    <label for="citySelect">City <span class="text-danger">*</span></label>
                                    <select id="citySelect" name="city" class="form-control" required>
                                        <option value="" disabled selected>Select a city</option>
                                        @foreach($geos as $geo)
                                            <option value="{{ $geo->city }}"
                                                    data-state="{{ $geo->state }}"
                                                    {{ ($servicezone->city ?? old('city')) == $geo->city ? 'selected' : '' }}>
                                                {{ $geo->city }}
                                            </option>
                                        @endforeach
                                    </select>
                                    <small class="help-block with-errors text-danger"></small>
                                </div>
                            </div>
                        </div>

                        {{-- Keep coordinates for backward compatibility --}}
                        <input
                            type="hidden"
                            name="coordinates"
                            id="coordinates"
                            value='{{ isset($servicezone->coordinates) ? json_encode($servicezone->coordinates) : "[]" }}'
                        >

                        {{-- Status --}}
                        <div class="form-group mb-3">
                            <label for="status">{{ __('messages.status') }}</label>
                            <select name="status" id="status" class="form-control">
                                <option value="1" {{ (isset($servicezone) && $servicezone->status == 1) ? 'selected' : '' }}>
                                    {{ __('messages.active') }}
                                </option>
                                <option value="0" {{ (isset($servicezone) && $servicezone->status == 0) ? 'selected' : '' }}>
                                    {{ __('messages.inactive') }}
                                </option>
                            </select>
                        </div>

                        @if(auth()->user()->can('service zone add'))
                            <button type="submit" class="btn btn-md btn-primary float-end">
                                {{ __('messages.save') }}
                            </button>
                        @endif
                    </form>
                </div>
            </div>
        </div>
    </div>

    @section('bottom_script')
    <script>
        const stateSelect = document.getElementById('stateSelect');
        const citySelect = document.getElementById('citySelect');
        const coordsInput = document.getElementById('coordinates');
        const geos = @json($geos);

        // Ensure coordinates stays a valid JSON array
        if (!coordsInput.value || coordsInput.value.trim() === '') {
            coordsInput.value = '[]';
        }

        // When state changes, filter cities
        stateSelect.addEventListener('change', () => {
            const selectedState = stateSelect.value;
            citySelect.innerHTML = '<option value="" disabled selected>Select a city</option>';

            if (selectedState) {
                const cities = geos
                    .filter(geo => geo.state === selectedState)
                    .map(geo => ({ city: geo.city, state: geo.state }))
                    .sort((a, b) => a.city.localeCompare(b.city));

                cities.forEach(geo => {
                    const opt = document.createElement('option');
                    opt.value = geo.city;
                    opt.textContent = geo.city;
                    opt.setAttribute('data-state', geo.state);
                    citySelect.appendChild(opt);
                });
                citySelect.disabled = false;
            } else {
                citySelect.disabled = true;
            }

            // Restore old/edit city value if present
            @if(old('city') || (isset($servicezone->city)))
                const oldCity = @json(old('city') ?? (isset($servicezone->city) ? $servicezone->city : null));
                if (oldCity && cities.some(geo => geo.city === oldCity)) {
                    citySelect.value = oldCity;
                }
            @endif
        });

        // When city changes, set the corresponding state
        citySelect.addEventListener('change', () => {
            const selectedCity = citySelect.value;
            const selectedOption = citySelect.querySelector(`option[value="${selectedCity}"]`);
            const correspondingState = selectedOption ? selectedOption.getAttribute('data-state') : '';

            if (correspondingState) {
                stateSelect.value = correspondingState;
            }
        });

        // Trigger state change to populate cities for edit form
        if (stateSelect.value) {
            stateSelect.dispatchEvent(new Event('change'));
        }

        // Basic client-side validation
        document.getElementById('servicezone').addEventListener('submit', function (e) {
            if (!stateSelect.value || !citySelect.value) {
                e.preventDefault();
                alert('Please select both State and City.');
                return false;
            }
            if (!coordsInput.value) coordsInput.value = '[]';
        });
    </script>
    @endsection
</x-master-layout>