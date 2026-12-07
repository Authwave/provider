@javascript
Feature: Application login customisation
  Background:
    Given the database is in the "user_administration" state
    And I sign in as the fixture administrator
    When I go to "/admin/customisation/"

  Scenario: Controls update an isolated responsive login preview
    Then the customisation editor should preview colour, logos and both colour modes
    And the customisation editor should fit narrow and wide screens

  Scenario: Customisation is saved for the selected application and can be reset
    When I fill in "Custom hex" with "#1570EF"
    And I edit the login CSS to ".auth-heading h1 { letter-spacing: 2px; }"
    And I press "Save settings"
    Then I should see "Customisation saved."
    And the "Custom hex" field should contain "#1570EF"
    And the selected application should have saved login branding
    And the customisation setup step should be checked
    And the account setup should show 3 of 7 complete
    When I reload the page
    Then the "Custom hex" field should contain "#1570EF"
    When I press "Reset to default"
    Then I should see "Default customisation restored."
    And the "Custom hex" field should contain "#C328D1"
    And the selected application should have no saved login branding
    And the customisation setup step should be unchecked
    And the account setup should show 2 of 7 complete

  Scenario: Light and dark logos can be uploaded and deleted independently
    When I upload light and dark login logos
    And I press "Save settings"
    Then I should see "Customisation saved."
    And both uploaded login logos should be saved
    And the customisation setup step should be checked
    When I delete the dark login logo
    And I press "Save settings"
    Then I should see "Customisation saved."
    And only the light login logo should be saved
    When I press "Reset to default"
    Then I should see "Default customisation restored."
    And no uploaded login logos should remain

  Scenario: Continue text contrasts with bright and dark brand colours
    Then the preview button should contrast with bright and dark brand colours in both modes
