@javascript
Feature: Users screen active-user comparison charts
  Background:
    Given the database is in the "user_administration" state
    And I sign in as the fixture administrator
    And the application has active-user comparison history
    When I go to "/admin/users/"

  Scenario: Full-width charts compare concurrent users above the current-user list
    Then I should not see "Latest login failures"
    And the active-user charts should show 2 current, 1 previous, 3 earlier and 5 peak users
    And the current users list should show 2 distinct users and "3 active sessions"
    And the active-user charts should fit narrow and wide screens
    And the Users page should fit narrow and wide screens

  Scenario: Both charts follow the selected comparison period through Flux
    When I compare active users over "Last 24 hours"
    Then the active-user chart should contain 25 points
    And the active-user charts should show 2 current, 0 previous, 0 earlier and 5 peak users
    When I compare active users over "Last 30 days"
    Then the active-user chart should contain 181 points
    And the active-user charts should show 2 current, 5 previous, 0 earlier and 5 peak users

  Scenario: Empty session history renders without invalid axes
    Given the application session history is empty
    When I reload the page
    Then the active-user charts should show 0 current, 0 previous, 0 earlier and 0 peak users
    And I should see "No users are currently logged in."

  Scenario: Radial hover is stable and its tooltip appears above the centre label
    When I go to "/admin/users/"
    Then the active-user charts should show 2 current, 1 previous, 3 earlier and 5 peak users
    And the radial tooltip should stay above the centre label without disrupting hover
    And moving across the radial rings should keep every ring visible
