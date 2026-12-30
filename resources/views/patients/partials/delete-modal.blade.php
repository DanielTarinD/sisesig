
<div class="modal fade"
     id="deletePatientModal"
     tabindex="-1"
     aria-labelledby="deletePatientModalLabel"
     aria-hidden="true">

    <div class="modal-dialog modal-dialog-centered">

        <div class="modal-content border-0 shadow">

            <div class="modal-header bg-danger text-white">

                <h5 class="modal-title"
                    id="deletePatientModalLabel">

                    <i class="bi bi-trash3 me-2"></i>
                    Eliminar paciente

                </h5>

                <button type="button"
                        class="btn-close btn-close-white"
                        data-bs-dismiss="modal"
                        aria-label="Cerrar">
                </button>

            </div>

            <form id="deletePatientForm" method="POST">

                @csrf
                @method('DELETE')

                <input type="hidden"
                       name="confirmed_count"
                       id="deletePatientConfirmedCount">

                <div class="modal-body p-4">

                    <div class="text-center mb-3">

                        <i class="bi bi-exclamation-triangle-fill
                                  text-danger"
                           style="font-size: 3rem;">
                        </i>

                        <h5 class="mt-3 fw-bold">
                            ¿Eliminar definitivamente al paciente?
                        </h5>

                    </div>

                    <div class="border rounded bg-light p-3 mb-3">

                        <div class="small text-muted mb-1">
                            Nombre del paciente
                        </div>

                        <div id="deletePatientName"
                             class="fw-bold fs-5 mb-3">
                            Consultando...
                        </div>

                        <hr>

                        <div class="text-center">

                            <div class="small text-muted">
                                Atenciones registradas
                            </div>

                            <div id="deletePatientFollowUps"
                                 class="display-5 fw-bold text-danger">
                                —
                            </div>

                        </div>

                    </div>

                    <div id="deletePatientError"
                         class="alert alert-danger d-none"
                         role="alert">
                    </div>

                    <div class="alert alert-warning mb-0">

                        <i class="bi bi-exclamation-circle me-1"></i>

                        Al confirmar se eliminarán permanentemente:

                        <ul class="mt-2 mb-2">

                            <li>El expediente del paciente.</li>

                            <li>Todo su historial de atenciones.</li>

                            <li>Los registros de signos vitales.</li>

                            <li>Las comorbilidades asociadas.</li>

                        </ul>

                        <strong>
                            Esta acción no se podrá deshacer.
                        </strong>

                    </div>

                </div>

                <div class="modal-footer">

                    <button type="button"
                            class="btn btn-outline-secondary"
                            data-bs-dismiss="modal">

                        Cancelar

                    </button>

                    <button type="submit"
                            id="deletePatientSubmit"
                            class="btn btn-danger"
                            disabled>

                        <i class="bi bi-trash3 me-1"></i>
                        Eliminar definitivamente

                    </button>

                </div>

            </form>

        </div>

    </div>

</div>

<script>
document.addEventListener('DOMContentLoaded', function () {

    const modal = document.getElementById('deletePatientModal');
    const form = document.getElementById('deletePatientForm');
    const patientName = document.getElementById('deletePatientName');
    const followUps = document.getElementById('deletePatientFollowUps');
    const confirmedCount = document.getElementById('deletePatientConfirmedCount');
    const submitButton = document.getElementById('deletePatientSubmit');
    const errorBox = document.getElementById('deletePatientError');

    let activeRequest = null;

    modal.addEventListener('show.bs.modal', async function (event) {

        const button = event.relatedTarget;

        if (activeRequest) {
            activeRequest.abort();
        }

        const controller = new AbortController();
        activeRequest = controller;

        form.removeAttribute('action');

        patientName.textContent = 'Consultando...';
        followUps.textContent = '—';
        confirmedCount.value = '';

        submitButton.disabled = true;
        submitButton.innerHTML =
            '<i class="bi bi-trash3 me-1"></i> Eliminar definitivamente';

        errorBox.classList.add('d-none');
        errorBox.textContent = '';

        try {

            const infoUrl = button.dataset.infoUrl;
            const deleteUrl = button.dataset.deleteUrl;

            const response = await fetch(infoUrl, {
                method: 'GET',
                credentials: 'same-origin',
                cache: 'no-store',
                signal: controller.signal,
                headers: {
                    'Accept': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest'
                }
            });

            if (!response.ok) {
                throw new Error('No fue posible consultar al paciente.');
            }

            const data = await response.json();

            if (activeRequest !== controller) {
                return;
            }

            if (!Number.isInteger(data.follow_ups_count) ||
                data.follow_ups_count < 0) {
                throw new Error('Respuesta no válida.');
            }

            patientName.textContent = data.name;
            followUps.textContent = data.follow_ups_count;
            confirmedCount.value = data.follow_ups_count;

            form.action = deleteUrl;

            submitButton.disabled = false;

        } catch (error) {

            if (error.name === 'AbortError' ||
                activeRequest !== controller) {
                return;
            }

            patientName.textContent = 'Información no disponible';

            errorBox.textContent =
                'No fue posible consultar la información del paciente. '
                + 'Cierre la ventana e intente nuevamente.';

            errorBox.classList.remove('d-none');

            submitButton.disabled = true;

        }

    });

    modal.addEventListener('hidden.bs.modal', function () {

        if (activeRequest) {
            activeRequest.abort();
            activeRequest = null;
        }

        form.removeAttribute('action');
        confirmedCount.value = '';
        submitButton.disabled = true;

    });

    form.addEventListener('submit', function (event) {

        if (submitButton.disabled ||
            confirmedCount.value === '' ||
            !form.getAttribute('action')) {

            event.preventDefault();
            return;

        }

        submitButton.disabled = true;

        submitButton.innerHTML =
            '<span class="spinner-border spinner-border-sm me-2"></span>'
            + 'Eliminando...';

    });

});
</script>
