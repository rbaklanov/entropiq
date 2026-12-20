import './bootstrap';
import ApexCharts from 'apexcharts';
import { moneyToggle, themeColor, prefersReducedMotion, onThemeChange } from './ink';

window.ApexCharts = ApexCharts;
window.themeColor = themeColor;
window.prefersReducedMotion = prefersReducedMotion;
window.onThemeChange = onThemeChange;

document.addEventListener('alpine:init', () => {
    window.Alpine.data('moneyToggle', moneyToggle);
});
