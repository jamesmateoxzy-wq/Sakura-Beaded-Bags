(function () {
  'use strict';

  const tooltip = document.createElement('div');
  tooltip.className = 'chart-data-tooltip';
  tooltip.id = 'chartDataTooltip';
  tooltip.setAttribute('role', 'tooltip');
  tooltip.hidden = true;
  document.body.appendChild(tooltip);

  let activePoint = null;
  let touchPinned = false;

  function chartPoint(target) {
    return target instanceof Element ? target.closest('[data-chart-tooltip]') : null;
  }

  function addLine(label, value, className) {
    const line = document.createElement('span');
    line.className = 'chart-data-tooltip-line' + (className ? ' ' + className : '');
    const name = document.createElement('span');
    name.textContent = label;
    const amount = document.createElement('strong');
    amount.textContent = value;
    line.append(name, amount);
    tooltip.appendChild(line);
  }

  function position(x, y) {
    const gap = 14;
    const edge = 8;
    const bounds = tooltip.getBoundingClientRect();
    let left = x + gap;
    let top = y + gap;

    if (left + bounds.width > window.innerWidth - edge) left = x - bounds.width - gap;
    if (top + bounds.height > window.innerHeight - edge) top = y - bounds.height - gap;

    tooltip.style.left = Math.max(edge, left) + 'px';
    tooltip.style.top = Math.max(edge, top) + 'px';
  }

  function show(point, x, y) {
    if (!point) return;
    activePoint = point;
    tooltip.replaceChildren();

    const period = document.createElement('strong');
    period.className = 'chart-data-tooltip-period';
    period.textContent = (point.dataset.tooltipPeriodLabel || 'Month') + ': ' +
      (point.dataset.tooltipPeriod || '');
    tooltip.appendChild(period);

    if (point.dataset.tooltipRevenue !== undefined) {
      addLine('Revenue', point.dataset.tooltipRevenue);
      addLine('Expenses', point.dataset.tooltipExpenses);
    } else {
      addLine(point.dataset.tooltipSeries || 'Sales', point.dataset.tooltipValue || '');
    }

    tooltip.hidden = false;
    position(x, y);
  }

  function showAtPoint(point) {
    const bounds = point.getBoundingClientRect();
    show(point, bounds.left + bounds.width / 2, bounds.top + Math.min(bounds.height / 2, 12));
  }

  function hide() {
    activePoint = null;
    touchPinned = false;
    tooltip.hidden = true;
  }

  document.addEventListener('pointerover', function (event) {
    const point = chartPoint(event.target);
    if (point && point !== activePoint) {
      touchPinned = false;
      show(point, event.clientX, event.clientY);
    }
  });

  document.addEventListener('pointermove', function (event) {
    const point = chartPoint(event.target);
    if (point && point === activePoint) position(event.clientX, event.clientY);
  });

  document.addEventListener('pointerout', function (event) {
    const point = chartPoint(event.target);
    if (!point || point === chartPoint(event.relatedTarget)) return;
    if (event.pointerType !== 'touch' && !touchPinned) hide();
  });

  document.addEventListener('pointerdown', function (event) {
    const point = chartPoint(event.target);
    if (event.pointerType === 'touch' && point) {
      if (point === activePoint && touchPinned) {
        hide();
      } else {
        touchPinned = true;
        show(point, event.clientX, event.clientY);
      }
    } else if (!point) {
      hide();
    }
  });

  document.addEventListener('focusin', function (event) {
    const point = chartPoint(event.target);
    if (point) {
      touchPinned = false;
      showAtPoint(point);
    }
  });

  document.addEventListener('focusout', function (event) {
    const point = chartPoint(event.target);
    if (point && point !== chartPoint(event.relatedTarget)) hide();
  });

  document.addEventListener('keydown', function (event) {
    if (event.key === 'Escape') hide();
  });

  window.addEventListener('resize', hide);
  window.addEventListener('scroll', hide, true);
})();
