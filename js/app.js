/* ==========================================================================
   1. DATE & WEEKDAY HELPERS
   ========================================================================== */

/**
 * Returns true if a YYYY-MM-DD string is Monday–Friday.
 */
function isWeekdayDateString(value) {
  if (!/^\d{4}-\d{2}-\d{2}$/.test(value)) return true;
  const [y, m, d] = value.split("-").map(Number);
  const dt = new Date(Date.UTC(y, m - 1, d));
  const day = dt.getUTCDay(); // 0 = Sun, 6 = Sat
  return day !== 0 && day !== 6;
}

/**
 * Snaps weekend dates (Saturday/Sunday) on a date input to the next Monday.
 */
function enforceWeekdayInput(input) {
  if (!input) return;

  input.addEventListener("change", () => {
    if (!input.value) return;
    if (!isWeekdayDateString(input.value)) {
      const [y, m, d] = input.value.split("-").map(Number);
      const dt = new Date(Date.UTC(y, m - 1, d));
      // Snap Saturday (+2) or Sunday (+1) to Monday
      const shift = dt.getUTCDay() === 6 ? 2 : 1;
      dt.setUTCDate(dt.getUTCDate() + shift);
      input.value = dt.toISOString().slice(0, 10);
      alert("Only weekdays (Monday–Friday) are allowed. Moved to the next Monday.");
    }
  });
}

/* ==========================================================================
   2. PAGE INITIALIZATION & FEATURES
   ========================================================================== */
document.addEventListener("DOMContentLoaded", () => {
  // --- Feature: Mark Attendance (Default Date & Bulk Status Toggles) ---
  const attendanceDateInput = document.getElementById("attendance_date");
  const markAllPresentBtn = document.getElementById("mark-all-present");
  const markAllAbsentBtn = document.getElementById("mark-all-absent");
  const studentRowsBody = document.getElementById("student-rows");

  if (attendanceDateInput && !attendanceDateInput.value) {
    const today = new Date().toISOString().split("T")[0];
    attendanceDateInput.value = today;
  }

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

  // --- Feature: Static / Offline Records Preview Filtering ---
  const filterForm = document.getElementById("filter-form");
  const filterDateInput = document.getElementById("filter_date");
  const filterClassSelect = document.getElementById("filter_class");
  const filterStatusSelect = document.getElementById("filter_status");
  const resetFilterBtn = document.getElementById("reset-filter");
  const recordsTbody = document.getElementById("records-tbody");

  function matchesStatusFilter(rowStatus, selectedStatus) {
    if (!selectedStatus) return true;
    if (selectedStatus === "absents_lates") {
      return rowStatus === "Absent" || rowStatus === "Late" || rowStatus === "Excused";
    }
    return rowStatus === selectedStatus;
  }

  filterForm?.addEventListener("submit", (event) => {
    // Allow normal PHP GET submission when served over HTTP from a .php page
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
  // --- Feature: Search Student by Name or Student ID in Mark Attendance ---
  const markSearchInput = document.getElementById("mark-student-search");
  const clearMarkSearchBtn = document.getElementById("clear-mark-search");
  const markSearchCount = document.getElementById("mark-search-count");
  const markTbody = document.getElementById("mark-attendance-tbody");

  if (markSearchInput && markTbody) {
    const studentRows = Array.from(markTbody.querySelectorAll("tr[data-student-name], tr[data-student-code]"));

    function filterMarkStudents() {
      const query = markSearchInput.value.trim().toLowerCase();
      let visibleCount = 0;

      studentRows.forEach((row) => {
        const name = (row.dataset.studentName || "").toLowerCase();
        const code = (row.dataset.studentCode || "").toLowerCase();
        const textFallback = row.textContent.toLowerCase();

        const matches =
          !query ||
          name.includes(query) ||
          code.includes(query) ||
          (!row.dataset.studentName && !row.dataset.studentCode && textFallback.includes(query));

        row.style.display = matches ? "" : "none";
        if (matches) {
          visibleCount += 1;
        }
      });

      if (markSearchCount) {
        markSearchCount.textContent = query
          ? `Showing ${visibleCount} of ${studentRows.length} students`
          : "";
      }
    }

    markSearchInput.addEventListener("input", filterMarkStudents);

    clearMarkSearchBtn?.addEventListener("click", () => {
      markSearchInput.value = "";
      filterMarkStudents();
      markSearchInput.focus();
    });
  }

  // --- Reusable Live Search by Name or Student ID ---
  function attachTableSearch({ inputId, clearId, countId, tbodyId }) {
    const input = document.getElementById(inputId);
    const clearBtn = document.getElementById(clearId);
    const countEl = document.getElementById(countId);
    const tbody = document.getElementById(tbodyId);

    if (!input || !tbody) return;

    const rows = Array.from(tbody.querySelectorAll("tr")).filter(
      (row) => row.dataset.studentName !== undefined || row.dataset.studentCode !== undefined
    );

    function applySearch() {
      const query = input.value.trim().toLowerCase();
      let matched = 0;

      rows.forEach((row) => {
        const name = (row.dataset.studentName || "").toLowerCase();
        const code = (row.dataset.studentCode || "").toLowerCase();
        const isMatch = !query || name.includes(query) || code.includes(query);

        row.style.display = isMatch ? "" : "none";
        if (isMatch) matched += 1;
      });

      if (countEl) {
        countEl.textContent = query ? `${matched} of ${rows.length} shown` : "";
      }
    }

    input.addEventListener("input", applySearch);
    clearBtn?.addEventListener("click", () => {
      input.value = "";
      applySearch();
      input.focus();
    });
  }

  attachTableSearch({
    inputId: "mark-student-search",
    clearId: "clear-mark-search",
    countId: "mark-search-count",
    tbodyId: "student-rows",
  });

  attachTableSearch({
    inputId: "records-student-search",
    clearId: null,
    countId: null,
    tbodyId: "records-tbody",
  });

  resetFilterBtn?.addEventListener("click", () => {
    if (filterDateInput) filterDateInput.value = "";
    if (filterClassSelect) filterClassSelect.value = "";
    if (filterStatusSelect) filterStatusSelect.value = "";
    recordsTbody?.querySelectorAll("tr").forEach((row) => {
      row.style.display = "";
    });
  });

  // --- Feature: Status Breakdown Legend Hover Preview & Click-to-Lock ---
  const legendList = document.getElementById("status-legend-list");
  const clearLegendBtn = document.getElementById("clear-legend-filter");
  const legendLockHint = document.getElementById("legend-lock-hint");

  if (legendList && recordsTbody) {
    let lockedStatus = "";
    let hoveredStatus = "";
    const legendItems = Array.from(legendList.querySelectorAll(".legend-item[data-status]"));

    function applyLegendHighlight() {
      const activeStatus = hoveredStatus || lockedStatus;
      const rows = Array.from(recordsTbody.querySelectorAll("tr"));

      rows.forEach((row) => {
        if (!row.dataset.status) {
          row.classList.remove("row-dimmed");
          return;
        }
        const isMatch = !activeStatus || row.dataset.status === activeStatus;
        row.classList.toggle("row-dimmed", !isMatch);
      });

      legendItems.forEach((item) => {
        item.classList.toggle("is-locked", item.dataset.status === lockedStatus);
      });

      if (legendLockHint) {
        legendLockHint.textContent = lockedStatus
          ? `Locked: ${lockedStatus}`
          : "Hover to preview · Click to lock";
      }
    }

    legendItems.forEach((item) => {
      const status = item.dataset.status || "";

      item.addEventListener("mouseenter", () => {
        hoveredStatus = status;
        applyLegendHighlight();
      });

      item.addEventListener("mouseleave", () => {
        if (hoveredStatus === status) {
          hoveredStatus = "";
          applyLegendHighlight();
        }
      });

      item.addEventListener("click", () => {
        lockedStatus = lockedStatus === status ? "" : status;
        applyLegendHighlight();
      });
    });

    clearLegendBtn?.addEventListener("click", () => {
      lockedStatus = "";
      hoveredStatus = "";
      applyLegendHighlight();
    });
  }

  // --- Feature: Weekday Enforcement Across Date Inputs ---
  enforceWeekdayInput(attendanceDateInput);
  enforceWeekdayInput(filterDateInput);
  enforceWeekdayInput(document.getElementById("excused_date"));
  enforceWeekdayInput(document.getElementById("warnings_date"));
  enforceWeekdayInput(document.getElementById("new_att_date"));
});