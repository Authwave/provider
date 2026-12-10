@javascript
Feature: Application login customisation
  Background:
    Given the database is in the "user_administration" state
    And I sign in as the fixture administrator
    When I go to "/admin/customisation/"

  Scenario: Controls update an isolated responsive login preview
    Then the customisation editor should preview colour, logos and both colour modes
    And the customisation editor should fit narrow and wide screens

  Scenario: GitHub UI theme is previewed and survives saving
    When I choose login UI theme "GitHub"
    Then the login preview should use Flair theme "github"
    When I press "Save settings"
    Then I should see "Customisation saved."
    And the selected login UI theme should be "GitHub"
    And the login preview should use Flair theme "github"
    When I reload the page
    Then the login preview should use Flair theme "github"
    When I press "Reset to default"
    Then the login preview should use Flair theme "bright"

  Scenario: No brand colour preserves the GitHub theme defaults after saving
    When I choose login UI theme "GitHub"
    And I choose login brand colour "none"
    Then the login preview should use the GitHub default button colours
    When I press "Save settings"
    Then I should see "Customisation saved."
    And the selected login UI theme should be "GitHub"
    And the "Custom hex" field should contain ""
    And the login preview should use the GitHub default button colours
    When I reload the page
    Then the login preview should use the GitHub default button colours
    When I choose login brand colour "#1570EF"
    Then the "Custom hex" field should contain "#1570EF"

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

  Scenario: Replacing PNG logos with SVG removes the previous files
    When I upload light and dark login logos
    And I press "Save settings"
    Then I should see "Customisation saved."
    When I replace the main login logo with an SVG
    And I press "Save settings"
    Then I should see "Customisation saved."
    And the main login logo should be SVG with no old PNG
    And only the dark login logo should remain PNG

  Scenario: Continue text contrasts with bright and dark brand colours
    Then the preview button should contrast with bright and dark brand colours in both modes
