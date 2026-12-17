window.reportCharts = window.reportCharts || {};
window.reportCharts.state = window.reportCharts.state || {};

function reportChartColors() {
    const isDark = document.documentElement.classList.contains('dark');
    return {
        tick: isDark ? '#94a3b8' : '#64748b',
        grid: isDark ? 'rgba(71,85,105,0.3)' : 'rgba(148,163,184,0.35)',
        line: '#3b82f6',
        fill: 'rgba(59,130,246,0.18)',
        palette: ['#3b82f6', '#10b981', '#f59e0b', '#8b5cf6', '#ec4899', '#06b6d4', '#ef4444', '#14b8a6'],
    };
}

function destroyChart(key) {
    if (window.reportCharts[key]) {
        window.reportCharts[key].destroy();
        window.reportCharts[key] = null;
    }
}

function setEmpty(canvas, message) {
    const empty = canvas?.parentElement?.querySelector('.zk-chart-empty');
    if (empty) {
        if (message) empty.textContent = message;
        empty.classList.remove('hidden');
    }
}

function hideEmpty(canvas) {
    const empty = canvas?.parentElement?.querySelector('.zk-chart-empty');
    if (empty) empty.classList.add('hidden');
}

function renderLine(canvasId, key, labels, values, label) {
    const canvas = document.getElementById(canvasId);
    if (!canvas || !window.Chart) return;
    destroyChart(key);

    if (!labels?.length) {
        setEmpty(canvas, 'No chart data in this range');
        return;
    }

    hideEmpty(canvas);
    const colors = reportChartColors();
    window.reportCharts[key] = new Chart(canvas.getContext('2d'), {
        type: 'line',
        data: {
            labels,
            datasets: [{
                label,
                data: values,
                borderColor: colors.line,
                backgroundColor: colors.fill,
                tension: 0.35,
                fill: true,
                pointRadius: 3,
                pointHoverRadius: 5,
            }],
        },
        options: {
            responsive: true,
            maintainAspectRatio: false,
            plugins: { legend: { display: false } },
            scales: {
                x: { ticks: { color: colors.tick, maxRotation: 0 }, grid: { color: colors.grid } },
                y: { beginAtZero: true, ticks: { color: colors.tick, precision: 0 }, grid: { color: colors.grid } },
            },
        },
    });
}

function renderBar(canvasId, key, labels, values, label) {
    const canvas = document.getElementById(canvasId);
    if (!canvas || !window.Chart) return;
    destroyChart(key);

    if (!labels?.length || values.every((v) => !v)) {
        setEmpty(canvas, 'No chart data in this range');
        return;
    }

    hideEmpty(canvas);
    const colors = reportChartColors();
    window.reportCharts[key] = new Chart(canvas.getContext('2d'), {
        type: 'bar',
        data: {
            labels,
            datasets: [{
                label,
                data: values,
                backgroundColor: colors.palette[0],
                borderRadius: 6,
            }],
        },
        options: {
            responsive: true,
            maintainAspectRatio: false,
            plugins: { legend: { display: false } },
            scales: {
                x: { ticks: { color: colors.tick, maxRotation: 0 }, grid: { display: false } },
                y: { beginAtZero: true, ticks: { color: colors.tick, precision: 0 }, grid: { color: colors.grid } },
            },
        },
    });
}

function renderDoughnut(canvasId, key, labels, values) {
    const canvas = document.getElementById(canvasId);
    if (!canvas || !window.Chart) return;
    destroyChart(key);

    if (!labels?.length) {
        setEmpty(canvas, 'No chart data in this range');
        return;
    }

    hideEmpty(canvas);
    const colors = reportChartColors();
    window.reportCharts[key] = new Chart(canvas.getContext('2d'), {
        type: 'doughnut',
        data: {
            labels,
            datasets: [{
                data: values,
                backgroundColor: colors.palette.slice(0, labels.length),
                borderWidth: 0,
                hoverOffset: 8,
            }],
        },
        options: {
            responsive: true,
            maintainAspectRatio: false,
            plugins: {
                legend: {
                    position: 'bottom',
                    labels: { color: colors.tick, boxWidth: 12 },
                },
            },
        },
    });
}

function rememberChart(name, render) {
    window.reportCharts.state[name] = render;
    render();
}

window.reportCharts.initAttendance = function (payload) {
    rememberChart('attendance', () => {
        renderLine('attendanceDailyChart', 'attendanceDaily', payload?.daily?.labels || [], payload?.daily?.values || [], 'Punches');
        renderDoughnut('attendanceDeviceChart', 'attendanceDevice', payload?.device?.labels || [], payload?.device?.values || []);
    });
};

window.reportCharts.initAndroid = function (payload) {
    rememberChart('android', () => {
        renderBar('androidHourChart', 'androidHour', payload?.byHour?.labels || [], payload?.byHour?.values || [], 'Punches');
        renderLine('androidFaceTrendChart', 'androidFaceTrend', payload?.faceTrend?.labels || [], payload?.faceTrend?.values || [], 'Face %');
        renderBar('androidTopDevicesChart', 'androidTopDevices', payload?.topDevices?.labels || [], payload?.topDevices?.values || [], 'Punches');
    });
};

window.reportCharts.initMarketing = function (payload) {
    rememberChart('marketing', () => {
        renderLine('marketingVisitsChart', 'marketingVisits', payload?.visitsOverTime?.labels || [], payload?.visitsOverTime?.values || [], 'Visits');
        renderDoughnut('marketingOutcomesChart', 'marketingOutcomes', payload?.outcomes?.labels || [], payload?.outcomes?.values || []);
    });
};

let themeRedrawTimer = null;
window.addEventListener('theme-changed', () => {
    clearTimeout(themeRedrawTimer);
    themeRedrawTimer = setTimeout(() => {
        Object.values(window.reportCharts.state || {}).forEach((render) => {
            if (typeof render === 'function') render();
        });
    }, 140);
});
