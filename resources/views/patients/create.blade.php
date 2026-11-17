@extends('layouts.app')

@section('title', 'Nuevo paciente')

@section('content')

<div class="d-flex justify-content-between align-items-center mb-3 page-heading">

    <div>
        <h2 class="fw-bold mb-1">
            <i class="bi bi-person-plus me-1"></i>
            Nuevo paciente
        </h2>

        <p class="text-muted mb-0">
            Capture el expediente del paciente.
        </p>
    </div>

    <a
        href="{{ route('patients.index') }}"
        class="btn btn-outline-secondary"
    >
        <i class="bi bi-x-lg"></i>
        <span class="mobile-hide-text ms-1">
            Cancelar
        </span>
    </a>

</div>


<form
    method="POST"
    action="{{ route('patients.store') }}"
    autocomplete="off"
>

    @include('patients._form')


    <div class="capture-actions no-print">

        <a
            href="{{ route('patients.index') }}"
            class="btn btn-outline-secondary"
        >
            Cancelar
        </a>

        <button
            type="submit"
            class="btn btn-primary"
        >
            <i class="bi bi-save me-1"></i>
            Guardar paciente
        </button>

    </div>

</form>

@endsection


@push('scripts')

<script>

$(function () {

    /*
    ==========================================================
    BÚSQUEDA DE PACIENTES EXISTENTES
    ==========================================================
    */

    let timer;


    $('#patient-name').on(
        'input',
        function () {

            clearTimeout(timer);


            const q =
                $(this)
                .val()
                .trim();


            const box =
                $('#name-suggestions')
                .empty();


            /*
            No buscar con menos de 2 caracteres
            */

            if (q.length < 2) {

                return;

            }


            /*
            Esperar 250 ms antes de consultar
            */

            timer = setTimeout(
                function () {

                    $.get(
                        '{{ route('patients.search') }}',
                        {
                            q: q
                        },
                        function (data) {

                            /*
                            Mostrar pacientes encontrados
                            */

                            data.forEach(
                                function (p) {

                                    box.append(

                                        $('<a/>', {

                                            href:
                                                '{{ url('/patients') }}/' +
                                                p.id,

                                            class:
                                                'list-group-item list-group-item-action',

                                            html:
                                                '<strong>' +
                                                $('<div>')
                                                    .text(p.name)
                                                    .html() +
                                                '</strong>' +

                                                '<small class="d-block text-muted">' +
                                                'Nacimiento: ' +
                                                $('<div>')
                                                    .text(p.date_of_birth)
                                                    .html() +
                                                '</small>'

                                        })

                                    );

                                }
                            );


                            /*
                            Si no existe
                            */

                            if (!data.length) {

                                box.append(

                                    $('<div/>', {

                                        class:
                                            'list-group-item text-muted',

                                        text:
                                            'No existe en el catálogo. Continúa para registrarlo.'

                                    })

                                );

                            }

                        }
                    );

                },
                250
            );

        }
    );


    /*
    ==========================================================
    CERRAR SUGERENCIAS AL HACER CLIC FUERA
    ==========================================================
    */

    $(document).on(
        'click',
        function (e) {

            if (
                !$(e.target).closest(
                    '#patient-name, #name-suggestions'
                ).length
            ) {

                $('#name-suggestions').empty();

            }

        }
    );

});

</script>

<script>
(function () {
    'use strict';

    const DB_NAME = 'salud_offline_patients';
    const DB_VERSION = 1;
    const STORE_NAME = 'pending_patients';
    const form = document.querySelector('form[action="{{ route('patients.store') }}"]');

    if (!form) return;

    // Generador de UUID compatible también con contextos donde randomUUID no existe.
    function generateUUID() {
        if (window.crypto && typeof window.crypto.randomUUID === 'function') {
            return window.crypto.randomUUID();
        }

        let bytes;
        if (window.crypto && typeof window.crypto.getRandomValues === 'function') {
            bytes = new Uint8Array(16);
            window.crypto.getRandomValues(bytes);
        } else {
            // Fallback para desarrollo HTTP en redes locales. UUID v4 con aleatoriedad de Math.random.
            bytes = Array.from({ length: 16 }, () => Math.floor(Math.random() * 256));
        }

        bytes[6] = (bytes[6] & 0x0f) | 0x40;
        bytes[8] = (bytes[8] & 0x3f) | 0x80;
        const hex = Array.from(bytes, byte => byte.toString(16).padStart(2, '0')).join('');

        return hex.slice(0, 8) + '-' + hex.slice(8, 12) + '-' + hex.slice(12, 16) + '-' +
            hex.slice(16, 20) + '-' + hex.slice(20, 32);
    }

    function openDatabase() {
        return new Promise((resolve, reject) => {
            if (!('indexedDB' in window)) {
                reject(new Error('Este navegador no permite IndexedDB.'));
                return;
            }

            const request = window.indexedDB.open(DB_NAME, DB_VERSION);

            request.onupgradeneeded = function () {
                const db = request.result;
                if (!db.objectStoreNames.contains(STORE_NAME)) {
                    db.createObjectStore(STORE_NAME, { keyPath: 'client_uuid' });
                }
            };

            request.onsuccess = () => resolve(request.result);
            request.onerror = () => reject(request.error || new Error('No se pudo abrir IndexedDB.'));
            request.onblocked = () => reject(new Error('La base local está bloqueada por otra pestaña.'));
        });
    }

    function writeToStore(operation, recordOrKey) {
        return openDatabase().then(db => new Promise((resolve, reject) => {
            let tx;
            try {
                tx = db.transaction(STORE_NAME, 'readwrite');
                const store = tx.objectStore(STORE_NAME);
                if (operation === 'put') store.put(recordOrKey);
                else if (operation === 'delete') store.delete(recordOrKey);
                else throw new Error('Operación de almacenamiento no válida.');
            } catch (error) {
                db.close();
                reject(error);
                return;
            }

            tx.oncomplete = () => { db.close(); resolve(); };
            tx.onerror = () => { db.close(); reject(tx.error || new Error('Falló la transacción local.')); };
            tx.onabort = () => { db.close(); reject(tx.error || new Error('La transacción local fue cancelada.')); };
        }));
    }

    function readPending() {
        return openDatabase().then(db => new Promise((resolve, reject) => {
            const tx = db.transaction(STORE_NAME, 'readonly');
            const request = tx.objectStore(STORE_NAME).getAll();
            request.onsuccess = () => { const records = request.result || []; db.close(); resolve(records); };
            request.onerror = () => { db.close(); reject(request.error || new Error('No se pudieron leer los registros locales.')); };
            tx.onabort = () => { db.close(); reject(tx.error || new Error('Lectura local cancelada.')); };
        }));
    }

    function getFormData() {
        const formData = new FormData(form);
        const data = {};

        formData.forEach((value, key) => {
            if (key === '_token' || key === 'confirm_duplicate') return;

            const normalizedKey = key.endsWith('[]') ? key.slice(0, -2) : key;
            if (Object.prototype.hasOwnProperty.call(data, normalizedKey)) {
                if (!Array.isArray(data[normalizedKey])) data[normalizedKey] = [data[normalizedKey]];
                data[normalizedKey].push(value);
            } else {
                data[normalizedKey] = value;
            }
        });

        // Checkbox desmarcado no se incluye en FormData.
        data.first_visit = data.first_visit || '0';
        data.comorbidities = data.comorbidities || [];

        // Estos campos están definidos como present/nullable en la validación Laravel.
        if (!Object.prototype.hasOwnProperty.call(data, 'diabetes_treatment')) data.diabetes_treatment = '';
        if (!Object.prototype.hasOwnProperty.call(data, 'hypertension_treatment')) data.hypertension_treatment = '';

        return data;
    }

    async function updatePendingBadge() {
        const pending = await readPending();
        let badge = document.getElementById('offline-pending-badge');

        if (!badge) {
            badge = document.createElement('div');
            badge.id = 'offline-pending-badge';
            badge.className = 'alert alert-info no-print mt-3';
            badge.setAttribute('role', 'status');
            form.parentNode.insertBefore(badge, form);
        }

        badge.textContent = pending.length
            ? 'Registros guardados en este dispositivo pendientes de sincronizar: ' + pending.length
            : 'Captura offline disponible. No hay registros pendientes.';
    }

    async function saveOffline(data) {
        const record = {
            client_uuid: generateUUID(),
            data: data,
            created_at: new Date().toISOString()
        };

        await writeToStore('put', record);
        form.reset();
        alert('Paciente guardado en este dispositivo. Se sincronizará cuando regrese la conexión.');
        await updatePendingBadge();
    }

    async function syncPending() {
        if (!navigator.onLine) return;

        let pending;
        try {
            pending = await readPending();
            if (!pending.length) {
                await updatePendingBadge();
                return;
            }
        } catch (error) {
            console.error('Error leyendo la cola offline:', error);
            return;
        }

        const csrf = document.querySelector('meta[name="csrf-token"]')?.content ||
            form.querySelector('input[name="_token"]')?.value;

        if (!csrf) {
            console.error('No se encontró el token CSRF; no se puede sincronizar.');
            return;
        }

        try {
            const response = await fetch('{{ route('patients.offlineSync') }}', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json',
                    'X-CSRF-TOKEN': csrf
                },
                credentials: 'same-origin',
                body: JSON.stringify({
                    items: pending.map(item => ({ client_uuid: item.client_uuid, data: item.data }))
                })
            });

            if (!response.ok) {
                console.error('Respuesta HTTP al sincronizar:', response.status, await response.text());
                return;
            }

            const json = await response.json();
            for (const result of (json.results || [])) {
                if (result.status === 'synced') {
                    await writeToStore('delete', result.client_uuid);
                    console.info('Registro sincronizado:', result.client_uuid);
                } else {
                    console.warn('Registro conservado para revisión:', result.client_uuid, result.status, result.message);
                }
            }

            await updatePendingBadge();
        } catch (error) {
            console.error('Error durante sincronización offline:', error);
        }
    }

    form.addEventListener('submit', async function (event) {
        // Con conexión se mantiene el flujo Laravel habitual.
        if (navigator.onLine) return;

        event.preventDefault();
        const submitButton = form.querySelector('button[type="submit"]');
        if (submitButton) submitButton.disabled = true;

        try {
            const data = getFormData();
            await saveOffline(data);
        } catch (error) {
            console.error('Error real al guardar offline:', error);
            alert('No se pudo guardar offline. Causa: ' + (error?.message || String(error)));
        } finally {
            if (submitButton) submitButton.disabled = false;
        }
    });

    window.addEventListener('online', syncPending);
    document.addEventListener('visibilitychange', function () {
        if (document.visibilityState === 'visible') syncPending();
    });

    updatePendingBadge().catch(error => console.error('Error mostrando contador offline:', error));
    syncPending();
})();
</script>


@endpush