document.addEventListener("DOMContentLoaded", () => {
  const attendanceDateInput = document.getElementById("attendance_date");
  const markAllPresentBtn = document.getElementById("mark-all-present");
  const markAllAbsentBtn = document.getElementById("mark-all-absent");
  const studentRowsBody = document.getElementById("student-rows");

  const filterForm = document.getElementById("filter-form");
  const filterDateInput = document.getElementById("filter_date");
  const filterClassSelect = document.getElementById("filter_class");
  const filterStatusSelect = document.getElementById("filter_status");
  const resetFilterBtn = document.getElementById("reset-filter");
  const recordsTbody = document.getElementById("records-tbody");

  // Default attendance date to today if empty
  if (attendanceDateInput && !attendanceDateInput.value) {
    const today = new Date().toISOString().split("T")[0];
    attendanceDateInput.value = today;
  }

  // Bulk set status radios for all visible student rows
  function setAllStatuses(statusValue) {
    if (!studentRowsBody) return;
    const radios = studentRowsBody.querySelectorAll(
      `input[type="radio"][value="${statusValue}"]`
    );
    radios.forEach((radio) => {
      radio.checked = true;
    });
  }

  markAllPresentBtn?.addEventListener("click", () => setAllStatuses("Present"));
  markAllAbsentBtn?.addEventListener("click", () => setAllStatuses("Absent"));

  function matchesStatusFilter(rowStatus, selectedStatus) {
    if (!selectedStatus) return true;
    if (selectedStatus === "absents_lates") {
      return rowStatus === "Absent" || rowStatus === "Late";
    }
    return rowStatus === selectedStatus;
  }

  // Client-side preview filter (when testing static HTML without PHP reload)
  filterForm?.addEventListener("submit", (event) => {
    if (
      !recordsTbody ||
      (window.location.protocol.startsWith("http") &&
        window.location.pathname.endsWith(".php"))
    ) {
      return;
    }
    event.preventDefault();

    const selectedDate = filterDateInput?.value || "";
    const selectedOption = filterClassSelect?.selectedOptions[0];
    const selectedClassLabel = selectedOption?.dataset.classLabel || "";
    const selectedStatus = filterStatusSelect?.value || "";

    const rows = recordsTbody.querySelectorAll("tr");
    rows.forEach((row) => {
      const rowDate = row.dataset.date || "";
      const rowClass = row.dataset.class || "";
      const rowStatus = row.dataset.status || "";

      const matchesDate = !selectedDate || rowDate === selectedDate;
      const matchesClass = !selectedClassLabel || rowClass === selectedClassLabel;
      const matchesStatus = matchesStatusFilter(rowStatus, selectedStatus);

      row.style.display =
        matchesDate && matchesClass && matchesStatus ? "" : "none";
    });
  });

  resetFilterBtn?.addEventListener("click", () => {
    if (filterDateInput) filterDateInput.value = "";
    if (filterClassSelect) filterClassSelect.value = "";
    if (filterStatusSelect) filterStatusSelect.value = "";
    recordsTbody?.querySelectorAll("tr").forEach((row) => {
      row.style.display = "";
    });
  });
});
function isWeekdayDateString(value) {
  if (!/^\d{4}-\d{2}-\d{2}$/.test(value)) return true;
  const [y, m, d] = value.split('-').map(Number);
  const dt = new Date(Date.UTC(y, m - 1, d));
  const day = dt.getUTCDay(); // 0 = Sun, 6 = Sat
  return day !== 0 && day !== 6;
}

function enforceWeekdayInput(input) {
  if (!input) return;

  input.addEventListener('change', () => {
    if (!input.value) return;
    if (!isWeekdayDateString(input.value)) {
      const [y, m, d] = input.value.split('-').map(Number);
      const dt = new Date(Date.UTC(y, m - 1, d));
      // Snap Saturday (+2) or Sunday (+1) to Monday
      const shift = dt.getUTCDay() === 6 ? 2 : 1;
      dt.setUTCDate(dt.getUTCDate() + shift);
      input.value = dt.toISOString().slice(0, 10);
      alert('Only weekdays (Monday–Friday) are allowed. Moved to the next Monday.');
    }
  });
}

document.addEventListener('DOMContentLoaded', () => {
  enforceWeekdayInput(document.getElementById('attendance_date'));
  enforceWeekdayInput(document.getElementById('filter_date'));
  enforceWeekdayInput(document.getElementById('excused_date'));
  enforceWeekdayInput(document.getElementById('warnings_date'));
  enforceWeekdayInput(document.getElementById('new_att_date'));
});