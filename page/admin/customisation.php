<?php
use Authwave\Admin\Application\ApplicationCatalogue;
use Authwave\Admin\Onboarding\AdminArea;
use Authwave\Model\{ApplicationRepository, ApplicationLogo, LogoUpload};
use Authwave\Session\FlashSession;
use GT\DomTemplate\Binder;
use GT\Input\Input;
use GT\Http\Response;
use GT\Http\Uri;

function go(Binder $binder, ApplicationCatalogue $applications, ApplicationRepository $repository,
	AdminArea $area, FlashSession $flash):void {
	$application = $repository->get($area->administrator(), $applications->selected()->identifier);
	$settings = $application->getThemes()[0]->colours ?? [];
	$binder->bindKeyValue("brandName", $application->name);
	$colour = $settings["primary"] ?? (isset($settings["uiTheme"]) ? "" : "#C328D1");
	$binder->bindKeyValue("brandColour", $colour);
	$binder->bindKeyValue("brandColourNone", $colour === "");
	$binder->bindKeyValue("brandCss", $settings["cssOverrides"] ?? "");
	foreach(["Authwave", "GitHub", "Teams", "Custom"] as $theme) {
		$binder->bindKeyValue("theme" . $theme, ($settings["uiTheme"] ?? "Authwave") === $theme);
	}
	$binder->bindKeyValue("brandLogo", ApplicationLogo::getPath($application) ?? "");
	$binder->bindKeyValue("brandDarkLogo", ApplicationLogo::getPath($application, "logo_dark") ?? "");
	$binder->bindKeyValue("brandingMessage", $flash->getFlash("branding") ?? "");
}

function do_save_branding(Input $input, ApplicationCatalogue $applications,
	ApplicationRepository $repository, AdminArea $area, FlashSession $flash, Response $response):void {
	$id = $applications->selected()->identifier;
	$repository->get($area->administrator(), $id);
	try {
		$colour = $input->get("brandColour", Input::DATA_BODY);
		if($input->get("colourPreset", Input::DATA_BODY) === "none") {
			$colour = "";
		}
		$theme = $input->get("brandTheme", Input::DATA_BODY);
		$css = $input->get("brandCss", Input::DATA_BODY) ?? "";
		if(!is_string($colour) || !is_string($theme) || !is_string($css)) {
			throw new InvalidArgumentException("Choose a brand colour and theme.");
		}
		$uploads = [];
		foreach(["brandLogo" => "logo", "brandDarkLogo" => "logo_dark"] as $field => $name) {
			$file = $input->getFile($field);
			if(!$file || $file->getError() === UPLOAD_ERR_NO_FILE) continue;
			$extension = $file->getError() === UPLOAD_ERR_OK && $file->getSize() <= 2 * 1024 * 1024
				? (new LogoUpload())->extension($file->getRealPath()) : null;
			if(!$extension) {
				throw new InvalidArgumentException("Upload a PNG, JPG, GIF, WebP, AVIF or static SVG logo up to 2 MB.");
			}
			$uploads[$name] = [$file, $extension];
		}
		$repository->saveBranding($area->administrator(), $id, $colour, $theme, $css);
		foreach(["brandLogo" => "logo", "brandDarkLogo" => "logo_dark"] as $field => $name) {
			$previous = glob("data/upload/$id/$name.*") ?: [];
			if(isset($uploads[$name])) {
				[$file, $extension] = $uploads[$name];
				$version = bin2hex(random_bytes(8));
				$file->moveTo("data/upload/$id/$name.$version.$extension");
			}
			if(isset($uploads[$name]) || $input->get("delete_" . $field, Input::DATA_BODY) === "yes") {
				foreach($previous as $path) {
					if(!unlink($path)) {
						throw new RuntimeException("Could not remove the previous application logo.");
					}
				}
			}
		}
		$flash->setFlash("Customisation saved.", "branding");
	}
	catch(InvalidArgumentException $error) {
		$flash->setFlash($error->getMessage(), "branding");
	}
	$response->redirect((new Uri("/admin/customisation/"))->withQueryValue("application", $id));
}

function do_reset_branding(ApplicationCatalogue $applications, ApplicationRepository $repository,
	AdminArea $area, FlashSession $flash, Response $response):void {
	$id = $applications->selected()->identifier;
	$repository->saveBranding($area->administrator(), $id, null);
	foreach(["logo", "logo_dark"] as $name) {
		foreach(glob("data/upload/$id/$name.*") ?: [] as $path) unlink($path);
	}
	$flash->setFlash("Default customisation restored.", "branding");
	$response->redirect((new Uri("/admin/customisation/"))->withQueryValue("application", $id));
}
