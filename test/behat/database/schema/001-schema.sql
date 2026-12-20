create table Application (
	id text primary key, name text not null, emailSendFrom text,
	emailSettings text, productionApplicationDeploymentId text
);
create table ApplicationDeployment (
	id text primary key, applicationId text not null, title text not null,
	secret text not null, providerHost text not null, clientHost text not null,
	clientLoginPath text not null, domainVerified integer not null default 0, clientConnected integer not null default 0, userLoggedIn integer not null default 0, emailPrefix text, emailFromName text, emailReplyTo text, emailSettings text
);
create table ApplicationTheme (applicationId text, colourScheme text, colours text);
create table User (
	id text primary key, applicationDeploymentId text not null, email text not null, hash text, createdAt text, clientNotificationStatus integer, clientNotificationAcknowledged integer, clientNotificationAction text,
	unique (applicationDeploymentId, email collate nocase),
	foreign key (applicationDeploymentId) references ApplicationDeployment(id) on delete restrict
);
create table Email (
	id text primary key, deploymentId text not null,
	sentAt text, sentMessageId text, createdAt text default CURRENT_TIMESTAMP,
	scheduledToSendAt text, subject text, toEmail text, senderName text,
	senderAddress text, textContent text, htmlContent text, deliveryFailedAt text,
	foreign key (deploymentId) references ApplicationDeployment(id) on delete restrict
);
create table UserAdmin (userId text, applicationId text, primary key (userId, applicationId));
create table Audit (
	id text primary key, action text, detail text, userId text, anonUserId text, createdAt text default CURRENT_TIMESTAMP
);

create table UserAuthCode (
    id text primary key, userId text not null, code text not null, hash text,
    createdAt text default CURRENT_TIMESTAMP,
    foreign key (userId) references User(id) on delete cascade
);

create table UserSession (
    id text primary key, userId text not null, createdAt text not null,
    expiresAt text, endedAt text,
    lastActivityAt text, idleTimeoutMinutes integer, managed integer not null default 0,
    clientEnforced integer not null default 0,
    foreign key (userId) references User(id) on delete cascade
);

create table ApplicationSessionPolicy (
    applicationId text primary key, maximumLifetimeMinutes integer not null,
    idleTimeoutMinutes integer not null,
    foreign key (applicationId) references Application(id) on delete cascade
);

create table EmailTemplate (
	applicationId text not null, scopeId text not null, deploymentId text,
	name text not null, subject text not null, htmlContent text not null,
	primary key (applicationId, scopeId, name),
	foreign key (applicationId) references Application(id) on delete cascade,
	foreign key (deploymentId) references ApplicationDeployment(id) on delete cascade
);

create table ClientSessionSecurity (
    deploymentId varchar(32) not null primary key,
    regeneration varchar(16) not null,
    reportedAt datetime not null,
    foreign key (deploymentId) references ApplicationDeployment(id) on delete cascade
);
