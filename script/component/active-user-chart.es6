import * as echarts from "echarts/core";
import {BarChart, LineChart} from "echarts/charts";
import {PolarComponent, GridComponent, LegendComponent, TooltipComponent, AriaComponent} from "echarts/components";
import {SVGRenderer} from "echarts/renderers";

echarts.use([BarChart, LineChart, PolarComponent, GridComponent, LegendComponent, TooltipComponent, AriaComponent, SVGRenderer]);

const charts = new Map();
const reducedMotion = window.matchMedia("(prefers-reduced-motion: reduce)");

function themeColour(element, name) {
	const sample = document.createElement("span");
	sample.style.color = `var(${name})`;
	sample.hidden = true;
	element.append(sample);
	const colour = getComputedStyle(sample).color;
	sample.remove();
	return colour;
}

function draw(element, entry) {
	const {payload, radial, timeline} = entry;
	const colours = ["--active-user-current", "--active-user-previous", "--active-user-earlier"]
		.map(name => themeColour(element, name));
	const text = themeColour(element, "--theme-color-text");
	const border = themeColour(element, "--theme-color-border");
	const common = {
		animation: !reducedMotion.matches,
		animationDuration: 450,
		textStyle: {fontFamily: getComputedStyle(element).fontFamily, color: text},
		aria: {enabled: true},
	};
	const ringData = payload.series.map((series, index) => ({
		name: series.name, value: series.count, itemStyle: {color: colours[index]},
	})).reverse();
	radial.setOption({
		...common,
		tooltip: {
			trigger: "item", confine: true, renderMode: "html", enterable: false,
			className: "active-user-tooltip", transitionDuration: 0,
			extraCssText: "white-space:pre-line;max-width:100%;box-sizing:border-box;",
			formatter: item => {
				const content = document.createElement("div");
				content.textContent = `${item.name}: ${item.value.toLocaleString()} users\nRecorded peak: ${payload.peak.toLocaleString()}`;
				return content;
			},
		},
		polar: {radius: ["42%", "90%"], center: ["50%", "50%"]},
		angleAxis: {type: "value", min: 0, max: Math.max(1, payload.peak), startAngle: 90, clockwise: true, show: false},
		radiusAxis: {type: "category", data: ringData.map(item => item.name), show: false},
		series: [{
			type: "bar", coordinateSystem: "polar", data: ringData, roundCap: true,
			barWidth: "65%", showBackground: true, backgroundStyle: {color: border, opacity: .2},
			// Keep ring appearance stable as hover moves between overlapping polar hit areas.
			emphasis: {disabled: true, focus: "none"},
		}],
	}, {notMerge: true});
	timeline.setOption({
		...common,
		tooltip: {
			trigger: "axis", confine: true, renderMode: "richText",
			formatter: items => items.map(item => {
				const series = payload.series[item.seriesIndex];
				const date = series.times[item.dataIndex].replace("T", " ").replace(/\+00:00$/, " UTC");
				return `${series.name}: ${Number(item.value).toLocaleString()} users\n${date}`;
			}).join("\n\n"),
		},
		legend: {data: payload.series.map(series => series.name), top: 0, right: 0, type: "scroll", icon: "circle", itemWidth: 8, itemHeight: 8, textStyle: {color: text}},
		grid: {left: 4, right: 12, top: 48, bottom: 12, containLabel: true},
		xAxis: {
			type: "category", data: payload.labels, boundaryGap: false,
			axisTick: {show: false}, axisLine: {lineStyle: {color: border}},
			axisLabel: {color: text, hideOverlap: true, showMinLabel: true, showMaxLabel: true, alignMinLabel: "left", alignMaxLabel: "right"},
		},
		yAxis: {
			type: "value", min: 0, minInterval: 1, splitNumber: 4,
			axisLabel: {color: text}, splitLine: {lineStyle: {color: border, opacity: .35}},
		},
		series: payload.series.map((series, index) => ({
			name: series.name, type: "line", data: series.values,
			showSymbol: false, itemStyle: {color: colours[index]},
			lineStyle: {color: colours[index], width: index === 0 ? 2.5 : 2, type: index === 0 ? "solid" : "dotted"},
			areaStyle: {color: colours[index], opacity: index === 0 ? .07 : .025},
		})),
	}, {notMerge: true});
}

function initialise() {
	for(const [element, entry] of charts) {
		if(!element.isConnected) {
			entry.observer.disconnect();
			entry.radial.dispose();
			entry.timeline.dispose();
			charts.delete(element);
		}
	}
	for(const element of document.querySelectorAll("[data-active-user-charts]")) {
		if(charts.has(element)) continue;
		element.hidden = false;
		const radial = echarts.init(element.querySelector("[data-active-user-radial]"), null, {renderer: "svg"});
		const timeline = echarts.init(element.querySelector("[data-active-user-timeline]"), null, {renderer: "svg"});
		const observer = new ResizeObserver(() => { radial.resize(); timeline.resize(); });
		observer.observe(element);
		const entry = {radial, timeline, observer, payload: JSON.parse(element.dataset.chart)};
		charts.set(element, entry);
		draw(element, entry);
	}
}

function redraw() {
	requestAnimationFrame(() => {
		for(const [element, entry] of charts) draw(element, entry);
	});
}

initialise();
document.addEventListener("flux:after-render", initialise);
document.addEventListener("authwave:color-scheme-change", redraw);
reducedMotion.addEventListener("change", redraw);
