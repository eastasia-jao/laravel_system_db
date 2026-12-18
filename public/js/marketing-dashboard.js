(function () {
    const data = window.marketingDashboardData || {};
    const colors = ['#16a34a', '#e11d48', '#f59e0b', '#2563eb'];
    const baseOptions = {
        responsive: true,
        maintainAspectRatio: false,
        plugins: { legend: { labels: { boxWidth: 12 } } },
    };
    const emptyPlugin = {
        id: 'marketingEmpty',
        afterDraw(chart) {
            const datasets = chart.data.datasets || [];
            if (!datasets.some(dataset => (dataset.data || []).some(value => Number(value) > 0))) {
                const { ctx, chartArea } = chart;
                ctx.save();
                ctx.fillStyle = '#64748b';
                ctx.textAlign = 'center';
                ctx.fillText('No data available.', (chartArea.left + chartArea.right) / 2, (chartArea.top + chartArea.bottom) / 2);
                ctx.restore();
            }
        },
    };

    if (typeof Chart !== 'undefined') {
        const completeness = document.getElementById('completenessChart');
        if (completeness) {
            new Chart(completeness, {
                type: 'doughnut',
                data: { labels: data.completeness?.labels || [], datasets: [{ data: data.completeness?.values || [], backgroundColor: colors }] },
                options: { ...baseOptions, cutout: '62%', scales: {} },
                plugins: [emptyPlugin],
            });
        }

        ['category', 'brand'].forEach(type => {
            const canvas = document.getElementById(type + 'Chart');
            if (!canvas) return;
            const chartData = data[type] || { labels: [], values: [] };
            new Chart(canvas, {
                type: 'bar',
                data: { labels: chartData.labels, datasets: [{ label: 'Products', data: chartData.values, backgroundColor: type === 'category' ? '#2563eb' : '#7c3aed' }] },
                options: { ...baseOptions, indexAxis: 'y', scales: { x: { beginAtZero: true, ticks: { precision: 0 } } } },
                plugins: [emptyPlugin],
            });
        });

        const trend = document.getElementById('trendChart');
        if (trend && data.trendHasData) {
            new Chart(trend, {
                type: 'line',
                data: { labels: data.trend?.labels || [], datasets: [{ label: 'New products', data: data.trend?.values || [], borderColor: '#0891b2', backgroundColor: 'rgba(8,145,178,.12)', fill: true, tension: .3 }] },
                options: { ...baseOptions, scales: { y: { beginAtZero: true, ticks: { precision: 0 } } } },
                plugins: [emptyPlugin],
            });
        }
    }

    document.querySelectorAll('.product-row').forEach(row => {
        row.addEventListener('click', () => {
            let product;
            try { product = JSON.parse(row.dataset.product); } catch (error) { return; }
            const content = document.getElementById('productDetailContent');
            if (!content) return;
            content.innerHTML = `
                <dl class="row">
                    <dt class="col-4">Name</dt><dd class="col-8">${product.name || '—'}</dd>
                    <dt class="col-4">Description</dt><dd class="col-8">${product.description || '—'}</dd>
                    <dt class="col-4">SKU</dt><dd class="col-8">${product.sku || '—'}</dd>
                    <dt class="col-4">Category</dt><dd class="col-8">${product.category || '—'}</dd>
                    <dt class="col-4">Brand</dt><dd class="col-8">${product.brand || '—'}</dd>
                    <dt class="col-4">Channel Listing Status</dt><dd class="col-8">${product.channel_listing_status || '—'}</dd>
                </dl>`;
        });
    });
})();
