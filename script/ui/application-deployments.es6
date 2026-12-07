function revealCreatedDeployment() {
	for(const panel of document.querySelectorAll("application-deployments [data-created-deployment]")) {
		const id = panel.dataset.createdDeployment;
		if(!id) continue;
		delete panel.dataset.createdDeployment;
		const details = document.getElementById(`deployment-${id}`);
		if(!details || !panel.contains(details)) continue;
		details.open = true;
		requestAnimationFrame(() => {
			if(details.isConnected) details.scrollIntoView({block: "start", behavior: "instant"});
		});
	}
}

revealCreatedDeployment();
document.addEventListener("flux:after-render", revealCreatedDeployment);
