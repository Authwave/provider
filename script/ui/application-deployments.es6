function revealSavedDeployment() {
	for(const panel of document.querySelectorAll("application-deployments [data-saved-deployment]")) {
		const id = panel.dataset.savedDeployment;
		if(!id) continue;
		delete panel.dataset.savedDeployment;
		const details = document.getElementById(`deployment-${id}`);
		if(!details || !panel.contains(details)) continue;
		details.open = true;
		requestAnimationFrame(() => {
			if(details.isConnected) details.scrollIntoView({block: "start", behavior: "instant"});
		});
	}
}

revealSavedDeployment();
document.addEventListener("flux:after-render", revealSavedDeployment);
