create table ClientSessionSecurity (
    deploymentId varchar(32) not null primary key,
    regeneration varchar(16) not null,
    reportedAt datetime not null,
    foreign key (deploymentId) references ApplicationDeployment(id) on delete cascade
);
