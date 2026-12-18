<?php
namespace Authwave\Model;

use GT\Dom\Element;
use GT\Dom\ProcessingInstruction;
use GT\Dom\XMLDocument;
use ErrorException;
use finfo;

readonly class LogoUpload {
	public function extension(string $path):?string {
		set_error_handler(function(int $severity, string $message):never {
			throw new ErrorException($message, 0, $severity);
		});
		try {
			return $this->inspect($path);
		}
		catch(ErrorException) {
			return null;
		}
		finally {
			restore_error_handler();
		}
	}

	private function inspect(string $path):?string {
		$mime = (new finfo(FILEINFO_MIME_TYPE))->file($path);
		$info = str_starts_with($mime ?: "", "image/") && $mime !== "image/svg+xml"
			? getimagesize($path) : false;
		if($info) {
			return match($info["mime"]) {
				"image/png" => "png", "image/jpeg" => "jpg", "image/gif" => "gif",
				"image/webp" => "webp", "image/avif" => "avif", default => null,
			};
		}
		$xml = file_get_contents($path);
		if($xml === false || $xml === "" || stripos($xml, "<!DOCTYPE") !== false) {
			return null;
		}
		$internalErrors = libxml_use_internal_errors();
		try {
			// Use a valid seed document so loadXML can report parsing failure explicitly.
			$document = new XMLDocument("<svg/>");
			$document->substituteEntities = false;
			if(!$document->loadXML($xml, LIBXML_NONET)
			|| $document->documentElement?->localName !== "svg"
			|| $document->documentElement->namespaceURI !== "http://www.w3.org/2000/svg") {
				return null;
			}
			if($this->hasProcessingInstruction($document)) {
				return null;
			}
			return $this->isPassiveSvg($document) ? "svg" : null;
		}
		finally {
			libxml_clear_errors();
			libxml_use_internal_errors($internalErrors);
		}
	}

	private function hasProcessingInstruction(XMLDocument|Element $node):bool {
		foreach($node->childNodes as $child) {
			if($child instanceof ProcessingInstruction
			|| ($child instanceof Element && $this->hasProcessingInstruction($child))) {
				return true;
			}
		}
		return false;
	}

	private function isPassiveSvg(XMLDocument $document):bool {
		$elements = ["svg", "g", "defs", "path", "rect", "circle", "ellipse", "line",
			"polyline", "polygon", "text", "tspan", "title", "desc", "linearGradient",
			"radialGradient", "stop", "clipPath", "mask", "pattern", "symbol", "use", "style"];
		$editorNamespaces = ["http://www.inkscape.org/namespaces/inkscape",
			"http://sodipodi.sourceforge.net/DTD/sodipodi-0.dtd"];
		foreach($document->getElementsByTagName("*") as $element) {
			$isSvg = $element->namespaceURI === "http://www.w3.org/2000/svg";
			if(($isSvg && !in_array($element->localName, $elements, true))
			|| (!$isSvg && !in_array($element->namespaceURI, $editorNamespaces, true))) {
				return false;
			}
			if($element->localName === "style"
			&& !$this->isPassiveAttribute("style", $element->textContent)) {
				return false;
			}
			foreach($element->attributes as $attribute) {
				if(!$this->isPassiveAttribute($attribute->localName, $attribute->value)) {
					return false;
				}
			}
		}
		return true;
	}

	private function isPassiveAttribute(string $name, string $value):bool {
		if(str_starts_with(strtolower($name), "on") || $name === "base"
		|| ($name === "href" && !preg_match('/^#[\w:.-]+$/D', $value))) {
			return false;
		}
		if(str_contains($value, "\\") || stripos($value, "@import") !== false) {
			return false;
		}
		preg_match_all('/url\s*\(([^)]*)\)/i', $value, $references);
		foreach($references[1] as $reference) {
			if(!preg_match('/^#[\w:.-]+$/D', trim($reference, " \t\n\r\"'"))) {
				return false;
			}
		}
		return true;
	}
}
