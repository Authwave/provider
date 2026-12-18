<?php

namespace Authwave\Model;

use InvalidArgumentException;
readonly class ApplicationTheme {

	public const
		COLOUR_PROPERTIES = [
			"primary" => "--theme-color-primary",
			"secondary" => "--theme-color-secondary",
			"codeInputBorder" => "--theme-code-input-border",
			"positive" => "--theme-color-success",
			"negative" => "--theme-color-danger",
			"warning" => "--theme-color-warning",
			"interactionShade" => "--theme-interaction-shade",
			"focusOutline" => "--theme-focus-color",
			"pageBackground" => "--theme-color-page",
			"panelBackground" => "--theme-color-surface",
			"panelBorder" => "--theme-color-border",
			"controlBorder" => "--theme-control-border",
			"controlBackground" => "--theme-control-background",
			"controlBorderHover" => "--theme-control-border-hover",
			"controlBackgroundActive" => "--theme-control-background-active",
			"controlHighlight" => "--theme-control-highlight",
			"controlShade" => "--theme-control-shade",
			"controlHighlightHover" => "--theme-control-highlight-hover",
			"controlShadeHover" => "--theme-control-shade-hover",
			"buttonBackground" => "--theme-button-background",
			"buttonText" => "--theme-button-text",
			"buttonPrimaryText" => "--theme-button-primary-text",
			"buttonPrimaryBackground" => "--theme-button-primary-background",
			"buttonBorder" => "--theme-button-border",
			"buttonPrimaryBorder" => "--theme-button-primary-border",
			"buttonBorderHover" => "--theme-button-border-hover",
			"buttonBackgroundActive" => "--theme-button-background-active",
			"buttonPrimaryBorderHover" => "--theme-button-primary-border-hover",
			"buttonPrimaryBackgroundActive" => "--theme-button-primary-background-active",
			"bodyText" => "--theme-color-text",
			"controlPlaceholder" => "--theme-color-muted",
			"headingText" => "--theme-color-heading",
			"linkText" => "--theme-link-color",
			"linkTextHover" => "--theme-link-hover-color",
			"linkTextActive" => "--theme-link-active-color",
			"linkBackgroundActive" => "--theme-link-active-background",
		]
	;
	/** @param array<string, mixed> $colours */
	public function __construct(
		public string $colourScheme,
		public array $colours,
		public string $applicationId,
	) {
		if (!in_array($colourScheme, ["light", "dark"], true)) {
			throw new InvalidArgumentException("Unknown colour scheme: {$colourScheme}");
		}
	}
	public static function fromJson(string $colourScheme, string $json, string $applicationId): self {
		$colours = json_decode($json, true);
		return new self($colourScheme, is_array($colours) ? $colours : [], $applicationId);
	}
	/** Choose the black or white text with the higher contrast against a six-digit hex colour. */
	public static function contrastingText(string $hex):string {
		if(!preg_match('/^#[0-9a-f]{6}$/iD', $hex)) {
			throw new InvalidArgumentException("Choose a six-digit hex colour.");
		}
		$channels = [];
		foreach(str_split(substr($hex, 1), 2) as $channel) {
			$value = hexdec($channel) / 255;
			$channels[] = $value <= .04045 ? $value / 12.92 : (($value + .055) / 1.055) ** 2.4;
		}
		$luminance = $channels[0] * .2126 + $channels[1] * .7152 + $channels[2] * .0722;
		return ($luminance + .05) / .05 >= 1.05 / ($luminance + .05) ? "#000000" : "#FFFFFF";
	}

	/** Match Bright's pink-to-violet hue shift and soft outline saturation/lightness. */
	public static function secondaryColour(string $hex):string {
		self::contrastingText($hex); // Validate the same opaque RGB format as the picker.
		[$r, $g, $b] = array_map(fn($channel) => hexdec($channel) / 255, str_split(substr($hex, 1), 2));
		$max = max($r, $g, $b);
		$delta = $max - min($r, $g, $b);
		$hue = $delta == 0 ? 0 : match($max) {
			$r => fmod(($g - $b) / $delta, 6),
			$g => ($b - $r) / $delta + 2,
			default => ($r - $g) / $delta + 4,
		};
		// The default #c328d1 becomes #9e77ed. Greys retain a neutral outline.
		$hue = fmod($hue * 60 - 35 + 360, 360);
		$saturation = $delta == 0 ? 0 : 118 / 154;
		$lightness = 178 / 255;
		$amplitude = $saturation * min($lightness, 1 - $lightness);
		$channels = [];
		foreach([0, 8, 4] as $offset) {
			$k = fmod($offset + $hue / 30, 12);
			$channels[] = (int)round(255 * ($lightness - $amplitude * max(-1, min($k - 3, 9 - $k, 1))));
		}
		return sprintf("#%02x%02x%02x", ...$channels);
	}

	public function flairTheme():string {
		return ($this->colours["uiTheme"] ?? null) === "GitHub" ? "github" : "bright";
	}

	public function toCss(): string {
		$declarations = [];
		$colours = $this->colours;
		$primary = $colours["primary"] ?? null;
		if(is_string($primary) && preg_match('/^#[0-9a-f]{6}$/iD', $primary)) {
			// Supply missing values for older branding while preserving explicit overrides.
			$colours["secondary"] ??= self::secondaryColour($primary);
			$colours["buttonPrimaryText"] ??= self::contrastingText($primary);
		}
		foreach (self::COLOUR_PROPERTIES as $key => $property) {
			$colour = $colours[$key] ?? null;
			// Whitelist both keys and values before embedding database content in CSS.
			if (is_string($colour) && preg_match(
				'/^#(?:[0-9a-f]{3}|[0-9a-f]{4}|[0-9a-f]{6}|[0-9a-f]{8})$/iD',
				$colour
			)) {
				$declarations[] = "{$property}: {$colour};";
			}
		}
		if (!$declarations) {
			return "";
		}

		return ':root[data-flair-theme="' . $this->flairTheme() . '"]'
			. "[data-color-scheme=\"{$this->colourScheme}\"] { "
			. implode(" ", $declarations) . " }";
	}
}
