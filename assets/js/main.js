/**
 * HajiriKhata Attendance System - Frontend Scripts
 */

document.addEventListener('DOMContentLoaded', function () {
    // 1. Mobile Sidebar Toggle
    const sidebar = document.getElementById('sidebar');
    const sidebarToggle = document.getElementById('sidebarToggle');
    const overlay = document.getElementById('sidebarOverlay');

    if (sidebarToggle && sidebar && overlay) {
        sidebarToggle.addEventListener('click', function () {
            sidebar.classList.toggle('show');
            overlay.classList.toggle('show');
        });

        overlay.addEventListener('click', function () {
            sidebar.classList.remove('show');
            overlay.classList.remove('show');
        });
    }

    // 2. Auto Dismiss Flash Alerts after 5 seconds
    const alerts = document.querySelectorAll('.alert-dismissible');
    alerts.forEach(function (alert) {
        setTimeout(function () {
            const bsAlert = bootstrap.Alert.getOrCreateInstance(alert);
            if (bsAlert) {
                bsAlert.close();
            }
        }, 5000);
    });

    // 3. Quick "Mark All" Attendance Controls
    const markAllPresentBtn = document.getElementById('markAllPresent');
    const markAllAbsentBtn = document.getElementById('markAllAbsent');
    const markAllLateBtn = document.getElementById('markAllLate');

    if (markAllPresentBtn) {
        markAllPresentBtn.addEventListener('click', function () {
            document.querySelectorAll('input[type="radio"][value="Present"]').forEach(function (radio) {
                radio.checked = true;
                highlightRow(radio);
            });
        });
    }

    if (markAllAbsentBtn) {
        markAllAbsentBtn.addEventListener('click', function () {
            document.querySelectorAll('input[type="radio"][value="Absent"]').forEach(function (radio) {
                radio.checked = true;
                highlightRow(radio);
            });
        });
    }

    if (markAllLateBtn) {
        markAllLateBtn.addEventListener('click', function () {
            document.querySelectorAll('input[type="radio"][value="Late"]').forEach(function (radio) {
                radio.checked = true;
                highlightRow(radio);
            });
        });
    }

    // Function to visually accent selected attendance status row
    function highlightRow(radio) {
        const row = radio.closest('tr');
        if (!row) return;
        row.classList.remove('table-success', 'table-danger', 'table-warning');
        if (radio.value === 'Present') row.classList.add('table-success', 'table-opacity-10');
        else if (radio.value === 'Absent') row.classList.add('table-danger', 'table-opacity-10');
        else if (radio.value === 'Late') row.classList.add('table-warning', 'table-opacity-10');
    }

    // Listen to changes on attendance radios
    document.querySelectorAll('.attendance-radio').forEach(function (radio) {
        radio.addEventListener('change', function () {
            highlightRow(this);
        });
    });

    // 4. Quick Live Search for Tables
    const searchInput = document.getElementById('tableSearch');
    if (searchInput) {
        searchInput.addEventListener('keyup', function () {
            const query = this.value.toLowerCase();
            const table = document.querySelector('.searchable-table tbody');
            if (table) {
                const rows = table.getElementsByTagName('tr');
                for (let i = 0; i < rows.length; i++) {
                    const text = rows[i].textContent.toLowerCase();
                    rows[i].style.display = text.includes(query) ? '' : 'none';
                }
            }
        });
    }

    // Semester analytics chart toggles
    document.querySelectorAll('[data-semester-chart-toggle]').forEach(function (button) {
        const container = document.getElementById(button.getAttribute('aria-controls'));
        const canvas = container ? container.querySelector('[data-semester-chart]') : null;
        let chart = null;
        let libraryWarningShown = false;

        if (!container || !canvas) return;

        button.addEventListener('click', function () {
            const showChart = container.hidden;
            container.hidden = !showChart;
            button.setAttribute('aria-expanded', showChart ? 'true' : 'false');
            button.textContent = showChart ? 'Hide graph' : 'Show graph';

            if (!showChart || chart) return;
            if (typeof Chart === 'undefined') {
                if (!libraryWarningShown) {
                    const warning = document.createElement('p');
                    warning.className = 'text-danger mb-0';
                    warning.textContent = 'The chart library did not load. Check your internet connection and reload.';
                    container.prepend(warning);
                    libraryWarningShown = true;
                }
                return;
            }

            const rows = JSON.parse(canvas.dataset.chartRows || '[]');
            chart = new Chart(canvas, {
                type: 'bar',
                data: {
                    labels: rows.map(function (row) { return row.label; }),
                    datasets: [
                        {
                            label: 'Attendance rate',
                            data: rows.map(function (row) { return row.rate; }),
                            borderColor: '#1d4ed8',
                            backgroundColor: '#3b82f6',
                            borderWidth: 1,
                            borderRadius: 6,
                            maxBarThickness: 80
                        }
                    ]
                },
                options: {
                    responsive: true,
                    maintainAspectRatio: false,
                    plugins: {
                        legend: { display: false },
                        title: {
                            display: true,
                            text: 'Attendance rate by semester'
                        },
                        tooltip: {
                            callbacks: {
                                label: function (context) {
                                    return 'Attendance rate: ' + context.parsed.y + '%';
                                }
                            }
                        }
                    },
                    scales: {
                        y: {
                            beginAtZero: true,
                            max: 100,
                            ticks: {
                                callback: function (value) { return value + '%'; }
                            },
                            title: { display: true, text: 'Attendance rate' }
                        }
                    }
                }
            });
        });
    });

    // 5. Tooltip initialization
    const tooltipTriggerList = [].slice.call(document.querySelectorAll('[data-bs-toggle="tooltip"]'));
    tooltipTriggerList.map(function (tooltipTriggerEl) {
        return new bootstrap.Tooltip(tooltipTriggerEl);
    });
});
