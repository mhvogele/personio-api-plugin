# **Personio Plugin**

 ``` 
|
|_personio-api-integration
  _includes
    -admin-page.php
    -form-handler.php
    -job-handler.php
    -log.php
    -post-application.php
    -token-handler.php

 personio-api-integration.php
  ``` 

  ### 01. personio-api-integration.php 
  initializes the plugin, loads the includes, registers it in the wordpress core

  ### 02. admin-page.php
  initializes the Wordpress Backend-UI and shows the current Key and the currently active Jobs in personio

  ### 03. form-handler.php
  is called, when a new elementor form record ist created - ergo each time a formular is sent out
  It has three steps it executes.
  ```
   01. calls token-handler to get or refresh API token
   02. calls job-handler to get all the jobs from the personio API
   03  calls post-application to create a post-request that adds the records data as an application  
       in personio
  ```

  ### 04. job-handler.php
  checks for token via token-handler and makes a get-request to 
  https://api.personio.de/v2/recruiting/jobs?limit=100
  returns the result as a HashMap (name/id)

  ### 05. log.php
  helper function to create better logs
  creates a logfile in the plugins root **'/logs/personio-api.log'**;

  ### 06. post-application.php
  builds the neede post-request either for the standard form or the individual quiz
  
  ### 07. token-handler.php
  generates a token and stores is it in a transient
  each time its called it checks for validation(23hours)
  if it is to old it generates a new one if its still valid, the token is returned