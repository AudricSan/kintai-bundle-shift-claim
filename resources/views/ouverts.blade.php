@component('layouts.app', ['titre' => __('shift_claim.page_title')])
    <h1>{{ __('shift_claim.page_title') }}</h1>
    <p>{{ __('shift_claim.page_hint') }}</p>

    @if (session('statut'))
        <p role="status">{{ session('statut') }}</p>
    @endif

    @if ($errors->any())
        <ul role="alert">
            @foreach ($errors->all() as $erreur)
                <li>{{ $erreur }}</li>
            @endforeach
        </ul>
    @endif

    @if (count($ouverts) > 0)
        <table class="table">
            <thead>
                <tr>
                    <th>{{ __('shift_claim.col_number') }}</th>
                    <th>{{ __('shift_claim.col_store') }}</th>
                    <th>{{ __('shift_claim.col_date') }}</th>
                    <th>{{ __('shift_claim.col_hours') }}</th>
                    <th>{{ __('shift_claim.col_status') }}</th>
                    <th></th>
                </tr>
            </thead>
            <tbody>
                @foreach ($ouverts as $ouvert)
                    <tr>
                        <td>#{{ $ouvert->id }}</td>
                        <td>{{ $ouvert->magasin }}</td>
                        <td>{{ $ouvert->date_locale }}</td>
                        <td>{{ $ouvert->heure_debut }} - {{ $ouvert->heure_fin }}@if ($ouvert->cede) ({{ __('shift_claim.ceded') }})@endif</td>
                        <td>
                            @if ($ouvert->ma_candidature === 'approuvee')
                                {{ __('shift_claim.my_approved') }}
                            @elseif ($ouvert->ma_candidature === 'en_attente')
                                {{ __('shift_claim.my_pending') }}
                            @else
                                <a href="{{ route('demandes.create') }}">{{ __('shift_claim.apply_link') }}</a>
                            @endif
                        </td>
                        <td>
                            @if ($ouvert->retirable)
                                <form method="post" action="{{ route('bundle.shift-claim.ouverts.retirer', $ouvert->id) }}">
                                    @csrf
                                    <button class="button" type="submit">{{ __('shift_claim.withdraw') }}</button>
                                </form>
                            @endif
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @else
        <p>{{ __('shift_claim.none') }}</p>
    @endif

    @if (count($magasins) > 0)
        <section class="card">
            <h2>{{ __('shift_claim.publish_title') }}</h2>
            <form method="post" action="{{ route('bundle.shift-claim.ouverts.publier') }}">
                @csrf
                <label for="sc-store">{{ __('shift_claim.field_store') }}</label>
                <select id="sc-store" name="store_id">
                    @foreach ($magasins as $magasin)
                        <option value="{{ $magasin->id }}">{{ $magasin->nom }}</option>
                    @endforeach
                </select>
                <label for="sc-date">{{ __('shift_claim.field_date') }}</label>
                <input id="sc-date" type="date" name="date" value="{{ old('date') }}">
                <label for="sc-start">{{ __('shift_claim.field_start') }}</label>
                <input id="sc-start" type="time" name="heure_debut" value="{{ old('heure_debut') }}">
                <label for="sc-end">{{ __('shift_claim.field_end') }}</label>
                <input id="sc-end" type="time" name="heure_fin" value="{{ old('heure_fin') }}">
                <label for="sc-break">{{ __('shift_claim.field_break') }}</label>
                <input id="sc-break" type="number" min="0" name="pause_minutes" value="{{ old('pause_minutes') }}">
                <label for="sc-notes">{{ __('shift_claim.field_notes') }}</label>
                <textarea id="sc-notes" name="notes" maxlength="500">{{ old('notes') }}</textarea>
                <p>{{ __('shift_claim.publish_or') }}</p>
                <label for="sc-shift">{{ __('shift_claim.field_shift') }}</label>
                <input id="sc-shift" type="number" min="1" name="shift_id" value="{{ old('shift_id') }}">
                <button class="button" type="submit">{{ __('shift_claim.publish') }}</button>
            </form>
        </section>
    @endif
@endcomponent
