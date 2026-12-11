function createPSMEvaluationForm() {

  // =====================================================
  // 1. FORM CONFIGURATION
  // =====================================================

  const form = FormApp.create(
    "Smart Piano Learning System – System Evaluation Form",
    false
  );

  form.setCollectEmail(false);
  form.setProgressBar(true);
  form.setShuffleQuestions(false);

  form.setConfirmationMessage(
    "Thank you for completing this evaluation.\n\n" +
    "Your valuable feedback is greatly appreciated " +
    "and will contribute to the improvement of the " +
    "Smart Piano Learning System."
  );

  // =====================================================
  // 2. PROJECT INFORMATION
  // =====================================================

  form.setDescription(
    "UNIVERSITI TUN HUSSEIN ONN MALAYSIA\n" +
    "Faculty of Computer Science and Information Technology\n\n" +

    "SYSTEM/APPLICATION EVALUATION FORM\n\n" +

    "Project Title: Smart Piano Learning System\n" +
    "Student Name: NG THENG CHUN\n" +
    "Matric No.: AI240118\n\n" +

    "Dear Respondent,\n\n" +

    "I am a final-year student at Universiti Tun Hussein " +
    "Onn Malaysia (UTHM). This evaluation is conducted " +
    "as part of my Final Year Project (PSM) to evaluate " +
    "the developed Smart Piano Learning System.\n\n" +

    "The Smart Piano Learning System is a web-based " +
    "platform that integrates interactive piano learning, " +
    "virtual piano practice, educational games, " +
    "performance analysis and music education management.\n\n" +

    "The purpose of this evaluation is to assess the " +
    "quality, usability and effectiveness of the " +
    "developed system.\n\n" +

    "Your feedback will help identify areas for " +
    "improvement and contribute to the further " +
    "development of the system.\n\n" +

    "INSTRUCTIONS\n\n" +

    "Please evaluate the developed system by indicating " +
    "your level of agreement with each statement " +
    "based on your experience using the system.\n\n" +

    "1 = Strongly Disagree\n" +
    "2 = Disagree\n" +
    "3 = Neutral\n" +
    "4 = Agree\n" +
    "5 = Strongly Agree\n\n" +

    "All evaluation statements are compulsory. " +
    "The final open-ended question is optional.\n\n" +

    "Thank you for your time and participation."
  );

  // =====================================================
  // 3. HELPER FUNCTIONS
  // =====================================================

  function addScale(title, description) {

    form.addScaleItem()
      .setTitle(title)
      .setHelpText(description)
      .setBounds(1, 5)
      .setLabels(
        "Strongly Disagree",
        "Strongly Agree"
      )
      .setRequired(true);

  }

  function addSection(title, description) {

    form.addPageBreakItem()
      .setTitle(title)
      .setHelpText(description);

  }

  // =====================================================
  // PART A – USER INTERFACE (UI)
  // 7 QUESTIONS
  // =====================================================

  form.addSectionHeaderItem()
    .setTitle("PART A – USER INTERFACE (UI)")
    .setHelpText(
      "Please evaluate the visual appearance and " +
      "presentation of the system."
    );

  addScale(
    "A1. Visual Appearance",
    "The system interface is visually appealing."
  );

  addScale(
    "A2. Colour Combination",
    "The colour combination used throughout the " +
    "system is appropriate."
  );

  addScale(
    "A3. Icons and Buttons",
    "The icons and buttons are easy to recognise."
  );

  addScale(
    "A4. Readability",
    "The font style and size are readable."
  );

  addScale(
    "A5. Screen Layout",
    "The screen layout is well organised."
  );

  addScale(
    "A6. Navigation",
    "Navigation between different pages is easy."
  );

  addScale(
    "A7. Information Presentation",
    "Information is presented clearly throughout " +
    "the system."
  );

  // =====================================================
  // PART B – SYSTEM FUNCTIONALITY
  // 7 QUESTIONS
  // =====================================================

  addSection(
    "PART B – SYSTEM FUNCTIONALITY",
    "Please evaluate the functionality and " +
    "effectiveness of the system."
  );

  addScale(
    "B1. Functionality",
    "The system functions I tested operate correctly."
  );

  addScale(
    "B2. Buttons and Menus",
    "The buttons and menus work as expected."
  );

  addScale(
    "B3. Input Validation",
    "The system provides appropriate feedback when " +
    "invalid information is entered."
  );

  addScale(
    "B4. Request Processing",
    "The system processes my requests correctly."
  );

  addScale(
    "B5. Learning Resources",
    "The learning resources provided by the system " +
    "are suitable for learning fundamental piano skills."
  );

  addScale(
    "B6. Interactive Features",
    "The interactive features support engagement " +
    "in piano learning activities."
  );

  addScale(
    "B7. Performance Feedback",
    "The performance feedback provided by the " +
    "system is useful for identifying areas " +
    "for improvement."
  );

  // =====================================================
  // PART C – USABILITY
  // 6 QUESTIONS
  // =====================================================

  addSection(
    "PART C – USABILITY",
    "Please evaluate how easily the system can " +
    "be learned and used."
  );

  addScale(
    "C1. Ease of Learning",
    "The system is easy to learn."
  );

  addScale(
    "C2. Ease of Use",
    "The system is easy to use."
  );

  addScale(
    "C3. Task Efficiency",
    "I can complete my intended tasks efficiently."
  );

  addScale(
    "C4. Instructions",
    "The instructions provided by the system " +
    "are clear and understandable."
  );

  addScale(
    "C5. Workflow",
    "The sequence of steps required to complete " +
    "tasks is logical."
  );

  addScale(
    "C6. Independent Usage",
    "I can operate the system independently " +
    "without additional assistance."
  );

  // =====================================================
  // PART D – PERFORMANCE
  // 4 QUESTIONS
  // =====================================================

  addSection(
    "PART D – PERFORMANCE",
    "Please evaluate the speed and responsiveness " +
    "of the system."
  );

  addScale(
    "D1. Response Time",
    "The system responds quickly to my actions."
  );

  addScale(
    "D2. Loading Speed",
    "Pages load within an acceptable time."
  );

  addScale(
    "D3. Performance Consistency",
    "The system maintains consistent performance " +
    "throughout my session."
  );

  addScale(
    "D4. Interactive Responsiveness",
    "The interactive features respond smoothly " +
    "without noticeable delays."
  );

  // =====================================================
  // PART E – DATA MANAGEMENT
  // 4 QUESTIONS
  // =====================================================

  addSection(
    "PART E – DATA MANAGEMENT",
    "Please evaluate how the system stores, " +
    "retrieves and updates information."
  );

  addScale(
    "E1. Data Storage",
    "Information entered into the system is " +
    "saved correctly."
  );

  addScale(
    "E2. Data Retrieval",
    "Previously saved information can be " +
    "retrieved accurately."
  );

  addScale(
    "E3. Data Modification",
    "Changes made to existing information are " +
    "updated correctly."
  );

  addScale(
    "E4. Data Consistency",
    "The information displayed across different " +
    "pages is consistent."
  );

  // =====================================================
  // PART F – SECURITY
  // 3 QUESTIONS
  // =====================================================

  addSection(
    "PART F – SECURITY",
    "Please evaluate the account access and " +
    "security features you experienced."
  );

  addScale(
    "F1. User Authentication",
    "The login authentication process " +
    "functions correctly."
  );

  addScale(
    "F2. Access Control",
    "The information and functions accessible " +
    "through my account are appropriate to " +
    "my assigned permissions."
  );

  addScale(
    "F3. Session Security",
    "The logout function successfully ends " +
    "my account session."
  );

  // =====================================================
  // PART G – RELIABILITY
  // 3 QUESTIONS
  // =====================================================

  addSection(
    "PART G – RELIABILITY",
    "Please evaluate the stability and consistency " +
    "of the system."
  );

  addScale(
    "G1. System Stability",
    "The system operates without unexpected " +
    "errors during use."
  );

  addScale(
    "G2. Error Recovery",
    "The system allows me to correct invalid " +
    "input and continue my task."
  );

  addScale(
    "G3. Consistent Operation",
    "The system produces consistent results " +
    "when the same operation is repeated " +
    "under the same conditions."
  );

  // =====================================================
  // PART H – OVERALL EVALUATION
  // 5 QUESTIONS
  // =====================================================

  addSection(
    "PART H – OVERALL EVALUATION",
    "Please evaluate your overall experience " +
    "and satisfaction with the developed system."
  );

  addScale(
    "H1. System Objectives",
    "The system meets its intended purpose of " +
    "supporting piano education."
  );

  addScale(
    "H2. System Usefulness",
    "The developed system is useful."
  );

  addScale(
    "H3. Learning Accessibility",
    "The system makes piano learning more accessible."
  );

  addScale(
    "H4. Recommendation",
    "I would recommend this system to others."
  );

  addScale(
    "H5. Overall Satisfaction",
    "Overall, I am satisfied with the " +
    "developed system."
  );

  // =====================================================
  // PART I – OPEN COMMENTS
  // 1 OPTIONAL QUESTION
  // =====================================================

  form.addSectionHeaderItem()
    .setTitle("PART I – OPEN COMMENTS")
    .setHelpText(
      "Your additional feedback is highly appreciated."
    );

  form.addParagraphTextItem()
    .setTitle("I1. Comments and Suggestions")
    .setHelpText(
      "Please share any strengths, weaknesses or " +
      "suggestions for improving the Smart Piano " +
      "Learning System."
    )
    .setRequired(false);

  // =====================================================
  // FORM VERIFICATION
  // =====================================================

  const scaleItems = form.getItems(
    FormApp.ItemType.SCALE
  );

  const paragraphItems = form.getItems(
    FormApp.ItemType.PARAGRAPH_TEXT
  );

  const requiredQuestions = scaleItems.filter(
    item => item.asScaleItem().isRequired()
  ).length;

  const totalQuestions =
    scaleItems.length + paragraphItems.length;

  // =====================================================
  // EXECUTION LOG
  // =====================================================

  Logger.log("========================================");
  Logger.log("FORM CREATED SUCCESSFULLY");
  Logger.log("========================================");

  Logger.log("Form Title:");
  Logger.log(form.getTitle());

  Logger.log("Editing Link:");
  Logger.log(form.getEditUrl());

  Logger.log("========================================");

  Logger.log("Total Questions: " + totalQuestions);
  Logger.log("Required Questions: " + requiredQuestions);
  Logger.log("Optional Questions: " + paragraphItems.length);
  Logger.log("Rating Scale: 1–5");
  Logger.log("Publication Status: Unpublished");

  Logger.log("========================================");

}