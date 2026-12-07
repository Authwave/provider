@admin-provider
Feature: Dedicated administration host with optional public registration
  Background:
    Given the database is in the "empty_provider" state

  Scenario: A new administrator can sign up on an empty provider and manage only their own applications
    When I go to "/"
    Then I should see "Log in to Authwave administration"
    When I sign up for administration as "first@example.test"
    Then the provider path should be "/admin/applications/"
    And I should see "Create your first application"
    And the account setup should show 1 of 7 complete
    When I fill in "Application name" with "First organisation app"
    And I press "Create application"
    Then I should see "First organisation app"
    When I start a fresh browser session
    And I go to "/"
    And I sign up for administration as "second@example.test"
    Then the provider path should be "/admin/applications/"
    And I should see "Create your first application"
    And I should not see "First organisation app"
    And the account setup should show 1 of 7 complete
