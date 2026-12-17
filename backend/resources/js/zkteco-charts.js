window.zkCharts = window.zkCharts || {};

function zkChartColors() {
    const isDark = document.documentElement.classList.contains('dark');
    return {
        tick: isDark ? '#94a3b8' : '#64748b',
        grid: isDark ? 'rgba(71,85,105,0.3)' : 'rgba(148,163,184,0.35)',
        placeholder: isDark ? '#475569' : '#94a3b8',
    };
}

function decodeB64Json(b64) {
    try {
        return JSON.parse(atob(b64));
    } catch {
        return {};
    }
}

function hideChartEmpty(canvas) {
    const empty = canvas?.parentElement?.querySelector('.zk-chart-empty');
    if (empty) {
        empty.classList.add('hidden');
    }
}

function showChartEmpty(canvas, message) {
    const empty = canvas?.parentElement?.querySelector('.zk-chart-empty');
    if (empty) {
        if (message) {
            empty.textContent = message;
        }
        empty.classList.remove('hidden');
    }
}

function setChartEmptyState(canvas, message) {
    canvas.width = 0;
    canvas.height = 0;
    showChartEmpty(canvas, message);
}

function initUploadChart() {
    const canvas = document.getElementById('uploadDistChart');
    if (!canvas || !window.Chart) return;

    const meta = document.getElementById('uploadDistChartMeta');
    const b64 = meta?.dataset.uploadStatsB64 || canvas.dataset.uploadStatsB64;
    if (!b64) return;

    const uploadStats = decodeB64Json(b64);
    const labels = Object.keys(uploadStats || {});
    const values = Object.values(uploadStats || {});
    const colors = zkChartColors();

    if (window.zkCharts.uploadDistChart) {
        window.zkCharts.uploadDistChart.destroy();
        window.zkCharts.uploadDistChart = null;
    }

    if (labels.length === 0) {
        setChartEmptyState(canvas, 'No upload data yet');
        return;
    }

    hideChartEmpty(canvas);

    window.zkCharts.uploadDistChart = new Chart(canvas.getContext('2d'), {
        type: 'doughnut',
        data: {
            labels,
            datasets: [{
                data: values,
                backgroundColor: ['#3b82f6', '#10b981', '#f59e0b', '#8b5cf6', '#ec4899', '#06b6d4'].slice(0, labels.length),
                borderWidth: 0,
                hoverOffset: 8,
            }],
        },
        options: {
            responsive: true,
            maintainAspectRatio: false,
            cutout: '60%',
            plugins: {
                legend: {
                    position: 'bottom',
                    labels: { color: colors.tick, font: { size: 10 }, boxWidth: 10, padding: 12 },
                },
            },
        },
    });
}

function initTimelineChart() {
    const canvas = document.getElementById('timelineChart');
    if (!canvas || !window.Chart) return;

    const meta = document.getElementById('timelineChartMeta');
    const b64 = meta?.dataset.timelineB64 || canvas.dataset.timelineB64;
    if (!b64) return;

    const timeline = decodeB64Json(b64);
    const colors = zkChartColors();

    if (window.zkCharts.timelineChart) {
        window.zkCharts.timelineChart.destroy();
        window.zkCharts.timelineChart = null;
    }

    if (!Array.isArray(timeline) || timeline.length === 0) {
        setChartEmptyState(canvas, 'No activity in selected range');
        return;
    }

    hideChartEmpty(canvas);

    const grouped = {};
    const allHours = new Set();

    timeline.forEach((t) => {
        allHours.add(t.hour);
        if (!grouped[t.endpoint]) grouped[t.endpoint] = {};
        grouped[t.endpoint][t.hour] = t.cnt;
    });

    const labels = [...allHours].sort();
    const palette = [
        'rgba(59,130,246,0.7)', 'rgba(16,185,129,0.7)', 'rgba(245,158,11,0.7)',
        'rgba(139,92,246,0.7)', 'rgba(236,72,153,0.7)', 'rgba(6,182,212,0.7)',
    ];

    const datasets = Object.entries(grouped).map(([endpoint, hours], i) => ({
        label: endpoint,
        data: labels.map((h) => hours[h] || 0),
        backgroundColor: palette[i % palette.length],
        borderColor: palette[i % palette.length],
        borderWidth: 1,
        borderRadius: 2,
    }));

    window.zkCharts.timelineChart = new Chart(canvas.getContext('2d'), {
        type: 'bar',
        data: {
            labels: labels.map((h) => new Date(h).toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' })),
            datasets,
        },
        options: {
            responsive: true,
            maintainAspectRatio: false,
            scales: {
                x: {
                    stacked: true,
                    ticks: { color: colors.tick, font: { size: 10 } },
                    grid: { color: colors.grid },
                },
                y: {
                    stacked: true,
                    ticks: { color: colors.tick, font: { size: 10 } },
                    grid: { color: colors.grid },
                },
            },
            plugins: {
                legend: { position: 'top', labels: { color: colors.tick, font: { size: 10 }, boxWidth: 12 } },
            },
            interaction: { intersect: false, mode: 'index' },
        },
    });
}

function initZkCharts() {
    initUploadChart();
    initTimelineChart();
}

let morphTimer = null;

function scheduleChartRefresh() {
    clearTimeout(morphTimer);
    morphTimer = setTimeout(initZkCharts, 120);
}

function bootZkCharts() {
    if (document.getElementById('uploadDistChart') || document.getElementById('timelineChart')) {
        initZkCharts();
    }
}

function waitForChart(callback, attempts = 40) {
    if (window.Chart) {
        callback();
        return;
    }

    if (attempts <= 0) {
        return;
    }

    setTimeout(() => waitForChart(callback, attempts - 1), 50);
}

function bootZkChartsWhenReady() {
    waitForChart(bootZkCharts);
}

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', bootZkChartsWhenReady);
} else {
    bootZkChartsWhenReady();
}

window.addEventListener('load', bootZkChartsWhenReady);

document.addEventListener('livewire:navigated', bootZkChartsWhenReady);

document.addEventListener('livewire:init', () => {
    if (!window.Livewire?.hook) return;

    Livewire.hook('morph.updated', () => scheduleChartRefresh());

    Livewire.hook('message.processed', () => scheduleChartRefresh());
});

window.addEventListener('theme-changed', () => scheduleChartRefresh());

window.initZkCharts = initZkCharts;
