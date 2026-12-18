function contrastingText(hex) {
	const channels = hex.slice(1).match(/../g).map(channel => {
		const value = parseInt(channel, 16) / 255;
		return value <= .04045 ? value / 12.92 : ((value + .055) / 1.055) ** 2.4;
	});
	const luminance = channels[0] * .2126 + channels[1] * .7152 + channels[2] * .0722;
	return (luminance + .05) / .05 >= 1.05 / (luminance + .05) ? "#000000" : "#FFFFFF";
}

// Keep the preview palette in sync with ApplicationTheme::secondaryColour.
function secondaryColour(hex) {
	const [r, g, b] = hex.slice(1).match(/../g).map(channel => parseInt(channel, 16) / 255);
	const max = Math.max(r, g, b);
	const delta = max - Math.min(r, g, b);
	const hue = delta === 0 ? 0 : max === r ? (g - b) / delta % 6
		: max === g ? (b - r) / delta + 2 : (r - g) / delta + 4;
	const rotated = (hue * 60 - 35 + 360) % 360;
	const lightness = 178 / 255;
	const amplitude = (delta === 0 ? 0 : 118 / 154) * Math.min(lightness, 1 - lightness);
	return "#" + [0, 8, 4].map(offset => {
		const k = (offset + rotated / 30) % 12;
		return Math.round(255 * (lightness - amplitude * Math.max(-1, Math.min(k - 3, 9 - k, 1))))
			.toString(16).padStart(2, "0");
	}).join("");
}

const editors = new WeakSet();

function initialise() {
	for(const editor of document.querySelectorAll("[data-branding-editor]")) {
		if(editors.has(editor)) continue;
		editors.add(editor);
		const form = editor.querySelector("[data-branding-form]");
		const frame = editor.querySelector("[data-login-preview]");
		let previewObserver;
		frame.addEventListener("load", () => {
			previewObserver?.disconnect();
			const body = frame.contentDocument?.body;
			if(!body) return;
			const fit = () => {
				frame.style.height = `${Math.ceil(Math.max(body.scrollHeight, body.getBoundingClientRect().height)) + 2}px`;
			};
			previewObserver = new ResizeObserver(fit);
			previewObserver.observe(body);
			fit();
		});
		const hex = form.elements.brandColour;
		const picker = editor.querySelector("[data-brand-colour-picker]");
		const logos = {};
		let timeout;
		function render() {
			if(hex.value !== "" && !/^#[a-f\d]{6}$/i.test(hex.value)) return;
			const hasColour = hex.value !== "";
			if(hasColour) picker.value = hex.value;
			for(const preset of form.querySelectorAll('[name="colourPreset"]')) {
				preset.checked = preset.value === "none" ? !hasColour
					: preset.value.toLowerCase() === hex.value.toLowerCase();
			}
			const dark = editor.querySelector('[name="previewMode"]:checked').value === "dark";
			const doc = document.implementation.createHTMLDocument("Login preview");
			const theme = form.elements.brandTheme.value === "GitHub" ? "github" : "bright";
			doc.documentElement.dataset.flairTheme = theme;
			doc.documentElement.dataset.colorScheme = dark ? "dark" : "light";
			const stylesheet = doc.createElement("link");
			stylesheet.rel = "stylesheet";
			stylesheet.href = new URL("/style.css", location.origin).href;
			doc.head.append(stylesheet);
			const style = doc.createElement("style");
			style.textContent = `${hasColour ? `:root[data-flair-theme="${theme}"] { --theme-color-primary:${hex.value}; --theme-color-secondary:${secondaryColour(hex.value)}; --theme-button-primary-text:${contrastingText(hex.value)}; }` : ""}
				body.dir--login { --authwave-space-topper:1.5rem; min-height:0; padding:1.5rem 1rem; margin:0; box-sizing:border-box; }
				body.dir--login > main { width:100%; max-width:26rem; min-width:0; box-sizing:border-box; margin:auto; }
				body.dir--login h1 { font-size:1.5rem; }
				${hasColour ? `body.dir--login button.primary { background:${hex.value}; border-color:${hex.value}; }` : ""}`;
			doc.head.append(style);
			doc.body.className = "dir--login";
			doc.body.innerHTML = `<main><header class="auth-heading"><img class="logo" alt="Brand logo"><h1>Log in to <span></span></h1><p>Enter your email address to log in or create an account.</p></header><form><label><span>Email address</span><input type="email" placeholder="e.g. you@example.com" tabindex="-1"></label><div class="actions"><button type="button" class="primary" tabindex="-1">Continue</button></div></form><footer><p><a>Cancel</a> and return to <span></span>.</p><p><a>Need help?</a></p></footer></main>`;
			for(const span of doc.querySelectorAll("h1 span, footer span")) span.textContent = editor.dataset.name;
			doc.querySelector("img").src = (dark && logos.brandDarkLogo) || logos.brandLogo || new URL("/asset/default-logo.svg", location.origin).href;
			const custom = doc.createElement("style");
			custom.textContent = form.elements.brandCss.value.replace(/</g, "");
			doc.head.append(custom);
			frame.srcdoc = "<!doctype html>" + doc.documentElement.outerHTML;
		}
		for(const field of editor.querySelectorAll("[data-logo-field]")) {
			const name = field.dataset.logoField;
			const image = field.querySelector("[data-logo-image]");
			const file = field.querySelector('input[type="file"]');
			const remove = field.querySelector("[data-delete-logo]");
			const update = url => {
				if(logos[name]?.startsWith("blob:")) URL.revokeObjectURL(logos[name]);
				logos[name] = url;
				image.src = url;
				image.parentElement.hidden = !url;
				remove.hidden = !url;
			};
			update(image.getAttribute("src") || "");
			file.addEventListener("change", () => {
				if(!file.files[0]) return;
				if(file.files[0].size > 2 * 1024 * 1024) {
					file.setCustomValidity("Choose a logo up to 2 MB.");
					file.reportValidity();
					return;
				}
				file.setCustomValidity("");
				form.elements[`delete_${name}`].value = "";
				update(URL.createObjectURL(file.files[0]));
				render();
			});
			remove.addEventListener("click", () => {
				file.value = "";
				file.setCustomValidity("");
				form.elements[`delete_${name}`].value = "yes";
				update("");
				render();
			});
		}
		editor.addEventListener("input", event => {
			if(event.target.name === "colourPreset") hex.value = event.target.value === "none" ? "" : event.target.value;
			if(event.target === picker) hex.value = picker.value;
			if(event.target.name === "brandTheme" && event.target.value === "Custom") editor.querySelector("[data-css-editor]").open = true;
			clearTimeout(timeout);
			timeout = setTimeout(render, event.target.name === "brandCss" ? 250 : 0);
		});
		render();
	}
}
initialise();
document.addEventListener("flux:after-render", initialise);
