document.addEventListener("DOMContentLoaded", () => {
  const attendanceDateInput = document.getElementById("attendance_date");
  const markAllPresentBtn = document.getElementById("mark-all-present");
  const markAllAbsentBtn = document.getElementById("mark-all-absent");
  const studentRowsBody = document.getElementById("student-rows");

  const filterForm = document.getElementById("filter-form");
  const filterDateInput = document.getElementById("filter_date");
  const filterClassSelect = document.getElementById("filter_class");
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

  // Client-side preview filter (when testing static HTML without PHP reload)
  // If using server-side PHP filtering via GET, remove this submit listener.
  filterForm?.addEventListener("submit", (event) => {
    if (!recordsTbody || window.location.protocol.startsWith("http") && window.location.pathname.endsWith(".php")) {
      return;
    }
    event.preventDefault();

    const selectedDate = filterDateInput?.value || "";
    const selectedOption = filterClassSelect?.selectedOptions[0];
    const selectedClassLabel = selectedOption?.dataset.classLabel || "";

    const rows = recordsTbody.querySelectorAll("tr");
    rows.forEach((row) => {
      const rowDate = row.dataset.date || "";
      const rowClass = row.dataset.class || "";

      const matchesDate = !selectedDate || rowDate === selectedDate;
      const matchesClass = !selectedClassLabel || rowClass === selectedClassLabel;

      row.style.display = matchesDate && matchesClass ? "" : "none";
    });
  });

  resetFilterBtn?.addEventListener("click", () => {
    if (filterDateInput) filterDateInput.value = "";
    if (filterClassSelect) filterClassSelect.value = "";
    recordsTbody?.querySelectorAll("tr").forEach((row) => {
      row.style.display = "";
    });
  });
});