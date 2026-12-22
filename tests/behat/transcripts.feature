@mod @mod_vrroom @vrroomcharacter @vrroomcharacter_ai
Feature: Teachers read students' conversations with AI characters
  In order to see how students practised
  As a teacher
  I need a sortable list of AI conversations and each conversation's transcript

  Background:
    Given the following "users" exist:
      | username | firstname | lastname | email                |
      | teacher1 | Terry     | Teacher  | teacher1@example.com |
      | student1 | Sally     | Student  | student1@example.com |
      | student2 | Sam       | Student  | student2@example.com |
    And the following "courses" exist:
      | fullname | shortname | summary |
      | Course 1 | C1        |         |
    And the following "course enrolments" exist:
      | user     | course | role           |
      | teacher1 | C1     | editingteacher |
      | student1 | C1     | student        |
      | student2 | C1     | student        |
    And the following "activities" exist:
      | activity | name    | course | idnumber |
      | vrroom   | Airport | C1     | vr1      |
    And the VR room "Airport" has an AI character "Security officer" with id "c-officer" needing "2" steps
    And the VR room character AI stub is on

  Scenario: A conversation that reaches the goal and one that does not are listed, and a transcript shows every line
    Given "student1" talks to "c-officer" in the VR room "Airport" saying:
      | Here is my laptop.  |
      | And here are my liquids. |
    And "student2" talks to "c-officer" in the VR room "Airport" saying:
      | Some nonsense |
    When I am on the "Airport" "vrroomcharacter_ai > Conversations" page logged in as "teacher1"
    Then I should see "Goal reached" in the "Sally Student" "table_row"
    And I should see "2 of 2" in the "Sally Student" "table_row"
    And I should see "Open" in the "Sam Student" "table_row"
    And I should see "0 of 2" in the "Sam Student" "table_row"
    And I click on "Transcript" "link" in the "Sally Student" "table_row"
    And I should see "Sally Student with Security officer"
    And I should see "Laptops out, please."
    And I should see "And here are my liquids."
    And I should see "Thank you, that helps."
    And I should not see "[["
