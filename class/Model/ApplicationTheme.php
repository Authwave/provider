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

	public function flairTheme():string {
		return ($this->colours["uiTheme"] ?? null) === "GitHub" ? "github" : "bright";
	}

	public function toCss(): string {
		$declarations = [];
		foreach (self::COLOUR_PROPERTIES as $key => $property) {
			$colour = $this->colours[$key] ?? null;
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
