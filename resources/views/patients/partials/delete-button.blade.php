<button type="button"
        class="btn btn-sm btn-outline-danger"
        data-bs-toggle="modal"
        data-bs-target="#deletePatientModal"
        data-info-url="{{ route('patients.deletionInfo', $patient) }}"
        data-delete-url="{{ route('patients.destroy', $patient) }}"
        title="Eliminar paciente">

    <i class="bi bi-trash3"></i>

    Eliminar

</button>