/**
 * The Khmer texts that only the admin panel uses. The rules are the same as for km.js. Technical names such as SKU,
 * PIN, Gateway and User ID stay English, and those without any Khmer word are not in this file.
 */
const kmAdmin = {
  nav: {
    label: 'ម៉ឺនុយ',
    open: 'បើកម៉ឺនុយ',
    commerce: 'ការលក់',
    inventory: 'ស្តុក',
    finance: 'ហិរញ្ញវត្ថុ',
    orders: 'ការបញ្ជាទិញ',
    packages: 'កញ្ចប់',
    reports: 'របាយការណ៍',
    suppliers: 'អ្នកផ្គត់ផ្គង់',
    logOut: 'ចាកចេញ',
  },

  login: {
    email: 'អ៊ីមែល',
    password: 'ពាក្យសម្ងាត់',
    submit: 'ចូលគណនី',
    submitting: 'កំពុងចូល...',
  },

  common: {
    all: 'ទាំងអស់',
    status: 'ស្ថានភាព',
    cost: 'ថ្លៃដើម',
    profit: 'ប្រាក់ចំណេញ',
    revenue: 'ចំណូល',
    refresh: 'ផ្ទុកឡើងវិញ',
    loadedAt: (time) => `ទិន្នន័យនៅម៉ោង ${time} (ម៉ោងកម្ពុជា)`,
    staleData: (time) => `ទិន្នន័យខាងក្រោមជាទិន្នន័យចាស់ នៅម៉ោង ${time} (ម៉ោងកម្ពុជា)។`,
    save: 'រក្សាទុក',
    cancel: 'បោះបង់',
    pages: 'ទំព័រ',
    previousPage: 'មុន',
    nextPage: 'បន្ទាប់',
    pageOf: (page, lastPage) => `ទំព័រទី ${page} នៃ ${lastPage}`,
  },

  // Statuses, reasons and delivery methods of the API. A code that is not in this list is shown in English.
  codes: {
    pending_payment: 'រង់ចាំបង់ប្រាក់',
    paid: 'បានបង់ប្រាក់',
    processing: 'កំពុងផ្ញើ',
    completed: 'ជោគជ័យ',
    manual_review: 'ត្រូវពិនិត្យ',
    failed: 'មិនជោគជ័យ',
    success: 'ជោគជ័យ',
    verified: 'ត្រឹមត្រូវ',
    late_payment: 'បង់ប្រាក់យឺត',
    duplicate_payment: 'បង់ប្រាក់ពីរដង',
    amount_mismatch: 'ចំនួនប្រាក់ខុស',
    payment_expired: 'មិនបានបង់ប្រាក់ទាន់ពេល',
    supplier_failed: 'អ្នកផ្គត់ផ្គង់ផ្ញើមិនបាន',
    out_of_stock: 'អស់ពីស្តុក',
    unsupported_value: 'SKU គ្មានតម្លៃកាត',
    delivery_unclear: 'មិនច្បាស់ថាបានផ្ញើហើយឬនៅ',
    api_direct: 'តាម API',
    pin_stock: 'PIN ពីស្តុក',
    available: 'នៅមាន',
    reserved: 'បានកក់ទុក',
    used: 'បានប្រើ',
    void: 'លែងប្រើ',
  },

  orders: {
    from: 'ពីថ្ងៃ (ម៉ោងកម្ពុជា)',
    to: 'ដល់ថ្ងៃ (ម៉ោងកម្ពុជា)',
    filter: 'ស្វែងរក',
    reset: 'សម្អាត',
    count: (total) => `ការបញ្ជាទិញចំនួន ${total}`,
    none: 'រកមិនឃើញការបញ្ជាទិញតាមការស្វែងរកនេះទេ។',
  },

  order: {
    back: 'ត្រឡប់ទៅបញ្ជីការបញ្ជាទិញ',
    changed: (status) => `បានរក្សាទុកហើយ។ ស្ថានភាពឥឡូវនេះ៖ ${status}`,
    playerName: 'ឈ្មោះអ្នកលេង',
    age: 'អាយុ និងលក្ខខណ្ឌ',
    ageConfirmed: 'បានបញ្ជាក់',
    method: 'វិធីផ្ញើ',
    supplier: 'អ្នកផ្គត់ផ្គង់',
    supplierReference: 'លេខយោងអ្នកផ្គត់ផ្គង់',
    reason: 'មូលហេតុ',
    moneyAndTime: 'ប្រាក់ និងពេលវេលា',
    profitIfCompleted: 'ប្រាក់ចំណេញ បើជោគជ័យ',
    createdAt: 'បញ្ជាទិញនៅ (ម៉ោងកម្ពុជា)',
    expiresAt: 'ផុតកំណត់នៅ (ម៉ោងកម្ពុជា)',
    paidAt: 'បង់ប្រាក់នៅ (ម៉ោងកម្ពុជា)',
    completedAt: 'ជោគជ័យនៅ (ម៉ោងកម្ពុជា)',
    attempts: 'ប្រវត្តិផ្ញើ',
    attemptedAt: 'ផ្ញើនៅ (ម៉ោងកម្ពុជា)',
    attemptError: 'កំហុស',
    payments: 'ការបង់ប្រាក់',
    noPayments: 'យើងមិនបានទទួលប្រាក់សម្រាប់ការបញ្ជាទិញនេះទេ។',
    receivedAt: 'ទទួលនៅ (ម៉ោងកម្ពុជា)',
    showPayload: 'បង្ហាញ',
  },

  review: {
    // By `failure_reason`.
    reasons: {
      late_payment: 'អតិថិជនបានបង់ប្រាក់ ក្រោយពេល KHQR ផុតកំណត់។',
      amount_mismatch: 'ប្រាក់ដែលអតិថិជនបានបង់ មិនត្រូវនឹងចំនួនប្រាក់ ឬរូបិយប័ណ្ណនៃការបញ្ជាទិញទេ។',
      supplier_failed: 'អតិថិជនបានបង់ប្រាក់ហើយ តែអ្នកផ្គត់ផ្គង់ផ្ញើមិនបាន។',
      out_of_stock: 'អតិថិជនបានបង់ប្រាក់ហើយ តែកញ្ចប់នេះអស់ពីស្តុក។',
      unsupported_value: 'អតិថិជនបានបង់ប្រាក់ហើយ តែ SKU របស់កញ្ចប់គ្មានតម្លៃកាត។',
      delivery_unclear: 'អតិថិជនបានបង់ប្រាក់ហើយ តែមិនច្បាស់ថាអ្នកផ្គត់ផ្គង់បានផ្ញើហើយឬនៅ។',
    },
    otherReason: 'ការបញ្ជាទិញនេះត្រូវការការសម្រេចរបស់អ្នក។',
    byHand:
      'សូមផ្ញើកញ្ចប់ជូនអតិថិជនដោយខ្លួនឯង ឬសងប្រាក់វិញ។ បន្ទាប់មក សូមកត់ត្រានៅទីនេះ។ ប្រព័ន្ធមិនផ្ញើ ហើយមិនសងប្រាក់ជំនួសអ្នកទេ។',
    withPin:
      'សូមបន្ថែម PIN តម្លៃនេះនៅទំព័រ Roblox PIN រួចកំណត់ថាជោគជ័យ។ អតិថិជននឹងទទួលបាន PIN ពីស្តុក។ បើមិនដូច្នេះទេ សូមសងប្រាក់អតិថិជនវិញ រួចកំណត់ថាមិនជោគជ័យ។',
    // Instead of the two texts above for `delivery_unclear`: the supplier may have delivered the order already.
    byHandUnclear:
      'សូមពិនិត្យការបញ្ជាទិញនេះក្នុងគណនីរបស់យើងនៅអ្នកផ្គត់ផ្គង់ជាមុនសិន ព្រោះអ្នកផ្គត់ផ្គង់អាចផ្ញើរួចហើយ។ បើបានផ្ញើហើយ សូមកំណត់ថាជោគជ័យ។ បើមិនបានផ្ញើទេ សូមផ្ញើដោយខ្លួនឯង ឬសងប្រាក់វិញ រួចកត់ត្រានៅទីនេះ។',
    withPinUnclear:
      'សូមពិនិត្យការបញ្ជាទិញនេះក្នុងគណនីរបស់យើងនៅអ្នកផ្គត់ផ្គង់ជាមុនសិន ព្រោះអ្នកផ្គត់ផ្គង់អាចលក់ PIN ឱ្យយើងរួចហើយ។ បើមាន PIN នៅទីនោះ សូមបន្ថែមវានៅទំព័រ Roblox PIN រួចកំណត់ថាជោគជ័យ។ បើគ្មានទេ សូមសងប្រាក់អតិថិជនវិញ រួចកំណត់ថាមិនជោគជ័យ។',
    // For a gift card in Robux. Our stock has no such cards, so this app cannot deliver one for the admin.
    withTopixPin:
      'សូមពិនិត្យការបញ្ជាទិញនេះក្នុងគណនី Topix របស់យើងជាមុនសិន។ បើមាន PIN នៅទីនោះ សូមផ្ញើវាទៅអតិថិជនដោយខ្លួនឯង រួចកំណត់ថាជោគជ័យ។ ទំព័ររបស់អតិថិជននឹងមិនបង្ហាញវាទេ។ បើគ្មានទេ សូមសងប្រាក់អតិថិជនវិញ រួចកំណត់ថាមិនជោគជ័យ។',
    markCompleted: 'កំណត់ថាជោគជ័យ',
    markFailed: 'កំណត់ថាមិនជោគជ័យ',
    order: (orderNumber, packageName, player) => `${orderNumber}៖ ${packageName} សម្រាប់ ${player}`,
    completedTitle: 'កំណត់ថាការបញ្ជាទិញនេះជោគជ័យមែនទេ?',
    failedTitle: 'កំណត់ថាការបញ្ជាទិញនេះមិនជោគជ័យមែនទេ?',
    completedCheck: 'សូមបន្តតែពេលអតិថិជនបានទទួលកញ្ចប់រួចហើយ។ ប្រាក់ចំណេញនឹងរាប់ចូលថ្ងៃនេះ។',
    pinCheck:
      'អតិថិជននឹងទទួលបាន PIN ពីស្តុក ហើយឃើញវានៅលើទំព័រនៃការបញ្ជាទិញ។ ប្រាក់ចំណេញនឹងរាប់ចូលថ្ងៃនេះ។',
    failedCheck:
      'សូមបន្តតែពេលអតិថិជនបានទទួលប្រាក់វិញរួចហើយ។ អតិថិជននឹងឃើញថាការបញ្ជាទិញនេះមិនជោគជ័យ។',
    noUndo: 'ធ្វើហើយ មិនអាចកែវិញបានទេ។',
    note: 'កំណត់ចំណាំ (បើមាន)',
    noteUnclear: 'តើគណនីរបស់យើងនៅអ្នកផ្គត់ផ្គង់បង្ហាញអ្វី? (ត្រូវបំពេញ)',
    noteHint: 'កំណត់ចំណាំនេះរក្សាទុកតែក្នុង log របស់ server។ ផ្នែកគ្រប់គ្រងមិនបង្ហាញវាទេ។',
    confirmCompleted: 'យល់ព្រម កំណត់ថាជោគជ័យ',
    confirmFailed: 'យល់ព្រម កំណត់ថាមិនជោគជ័យ',
    // By `error.code`, where the text of km.js would not explain enough.
    errors: {
      VALIDATION_FAILED: 'ការបញ្ជាទិញនេះលែងត្រូវពិនិត្យហើយ។ សូមបិទផ្ទាំងនេះ រួចផ្ទុកការបញ្ជាទិញឡើងវិញ។',
      PIN_OUT_OF_STOCK: 'គ្មាន PIN តម្លៃនេះក្នុងស្តុកទេ។ សូមបន្ថែម PIN នៅទំព័រ Roblox PIN ជាមុនសិន។',
      DELIVERY_UNAVAILABLE: 'ផ្ញើ PIN មិនបានទេ ព្រោះការកំណត់របស់ server មិនត្រឹមត្រូវ។ ការបញ្ជាទិញនេះមិនបានប្ដូរទេ។',
    },
  },

  mismatch: {
    label: 'បញ្ហាការបង់ប្រាក់',
    title: 'យើងបានទទួលប្រាក់ខុសចំនួនសម្រាប់ការបញ្ជាទិញនេះ។',
    settledTitle: 'បញ្ហាការបង់ប្រាក់ (ដោះស្រាយរួច)',
    help: 'សូមផ្ទៀងផ្ទាត់ការបង់ប្រាក់ខាងក្រោមជាមួយគណនី Bakong។ សូមសងប្រាក់ដែលអតិថិជនបានបង់លើស រួចសរសេរនៅទីនេះថាអ្នកបានធ្វើអ្វី។ ប្រព័ន្ធមិនសងប្រាក់ជំនួសអ្នកទេ។',
    note: 'តើអ្នកបានធ្វើអ្វី?',
    settle: 'កំណត់ថាដោះស្រាយរួច',
    settled: 'បានកំណត់ថាបញ្ហាការបង់ប្រាក់ដោះស្រាយរួច។',
    alreadySettled: 'មានគេដោះស្រាយបញ្ហានេះរួចហើយ។ សូមផ្ទុកការបញ្ជាទិញឡើងវិញ។',
  },

  packages: {
    create: 'បង្កើតកញ្ចប់ថ្មី',
    createFor: (game) => `កញ្ចប់ថ្មីសម្រាប់ ${game}`,
    edit: 'កែ',
    action: 'សកម្មភាព',
    saved: (name) => `បានរក្សាទុក ${name}។`,
    none: 'មិនទាន់មានកញ្ចប់នៅឡើយទេ។',
    active: 'កំពុងលក់',
    inactive: 'ឈប់លក់',
    paused: 'បានផ្អាកលក់',
    price: 'តម្លៃលក់',
    loss: 'ខាត',
    name: 'ឈ្មោះ',
    costUsd: 'ថ្លៃដើម (USD)',
    priceUsd: 'តម្លៃលក់ (USD)',
    profitPerSale: 'ប្រាក់ចំណេញក្នុងការលក់ម្ដង៖',
    backupSku: 'Backup SKU (បើមាន)',
    robloxSku:
      'SKU កំណត់អ្វីដែលអតិថិជនទទួលបាន។ ឧទាហរណ៍ RBX-PIN-10 យក PIN តម្លៃ $10 ពីស្តុក។ RBX-PIN-1000 Robux ទិញ PIN 1000 Robux ពី Topix។ robux_viaid:100 ផ្ញើ 100 Robux តាម supplier ដែលកំណត់ក្នុង ROBLOX_SUPPLIER_DRIVER (Topix ឬ Limblox)។',
    badgeNote: 'កំណត់ចំណាំលើកញ្ចប់ (បើមាន)',
    badgeNoteExample: 'ទិញបានម្ដងគត់ក្នុងមួយគណនី',
    isActive: 'កំពុងលក់៖ អតិថិជនអាចទិញកញ្ចប់នេះបាន',
    // The rules of API-CONTRACT.md, Section 5.5, by field. The server only explains them in English.
    rules: {
      name: 'សូមបំពេញឈ្មោះ យ៉ាងវែង 255 តួ។',
      primary_sku: 'សូមបំពេញ SKU យ៉ាងវែង 255 តួ។',
      backup_sku: 'សូមបំពេញយ៉ាងវែង 255 តួ។',
      cost_price: 'សូមបំពេញចំនួនពី 0 ដល់ 9999.99 (យ៉ាងច្រើន 2 ខ្ទង់ក្រោយចំណុច)។',
      sell_price_usd: 'សូមបំពេញចំនួនពី 0.01 ដល់ 9999.99 (យ៉ាងច្រើន 2 ខ្ទង់ក្រោយចំណុច)។',
      badge_note: 'សូមបំពេញយ៉ាងវែង 255 តួ។',
    },
  },

  // The switch for the sale of Robux, above the packages of Roblox.
  robux: {
    onSale: 'កំពុងលក់។',
    paused: 'បានផ្អាកលក់។ អតិថិជនឃើញថា អស់ស្តុកបណ្តោះអាសន្ន។',
    allInactive:
      'កញ្ចប់ robux_viaid ទាំងអស់ឈប់លក់។ អតិថិជនឃើញថា អស់ស្តុកបណ្តោះអាសន្ន។ បើអ្នកបើកលក់វិញ កញ្ចប់ទាំងនេះនឹងដាក់លក់ទាំងអស់។',
    noPackage: 'មិនទាន់មានកញ្ចប់ robux_viaid ទេ។ អតិថិជនឃើញថា អស់ស្តុកបណ្តោះអាសន្ន។',
    stop: 'ផ្អាកលក់',
    start: 'បើកលក់វិញ',
    stopped: 'បានផ្អាកលក់ Robux។',
    started: 'បានបើកលក់ Robux វិញ។',
  },

  report: {
    title: 'របាយការណ៍ប្រចាំថ្ងៃ',
    date: 'ថ្ងៃខែឆ្នាំ',
    dayHint: 'មួយថ្ងៃគិតពីម៉ោង 12 យប់ ដល់ម៉ោង 12 យប់ តាមម៉ោងកម្ពុជា។',
    chooseDate: 'សូមជ្រើសរើសថ្ងៃ។',
    completed: 'ជោគជ័យក្នុងថ្ងៃនោះ',
    completedOrders: 'ការបញ្ជាទិញជោគជ័យ',
    completedByGame: 'ការបញ្ជាទិញជោគជ័យតាមហ្គេម',
    noneCompleted: 'គ្មានការបញ្ជាទិញជោគជ័យក្នុងថ្ងៃនោះទេ។',
    created: 'បញ្ជាទិញក្នុងថ្ងៃនោះ',
    failed: 'មិនជោគជ័យ ឬមិនបានបង់ប្រាក់',
  },

  // What a supplier can tell us, and which of its products a package is.
  suppliers: {
    capabilities: 'អ្វីដែលប្រព័ន្ធរបស់អ្នកផ្គត់ផ្គង់អាចប្រាប់យើង',
    capability: {
      authentication: 'ការចូលប្រើដោយ key',
      balance: 'សមតុល្យគណនី',
      catalogue: 'បញ្ជីទំនិញ',
      stock_quantity: 'ចំនួនស្តុក',
      availability: 'ប្រាប់ថានៅមានលក់',
      pricing: 'តម្លៃ',
      order_submission: 'ការផ្ញើការបញ្ជាទិញ',
      order_status: 'ស្ថានភាពការបញ្ជាទិញ',
      webhooks: 'ដំណឹងស្វ័យប្រវត្តិ (Webhook)',
      rate_limits: 'ចំនួនសំណួរក្នុងមួយនាទី',
      errors: 'សារកំហុស',
      sandbox: 'កន្លែងសាកល្បង (Sandbox)',
    },
    // How well we know it.
    evidence: {
      verified: 'បានបញ្ជាក់',
      not_supported: 'មិនមាន',
      unknown: 'មិនដឹងច្បាស់',
      not_tested: 'មិនទាន់សាកល្បង',
    },
    mappings: 'កញ្ចប់ និងទំនិញរបស់អ្នកផ្គត់ផ្គង់',
    mappingsHint:
      'ប្រព័ន្ធភ្ជាប់កញ្ចប់នីមួយៗតាម SKU។ សូមពិនិត្យថាទំនិញត្រូវនឹងកញ្ចប់ រួចកំណត់ថាបានផ្ទៀងផ្ទាត់។ ការកំណត់នេះមិនប្ដូរអ្វីដែលអតិថិជនអាចទិញបានទេ។',
    product: 'ទំនិញ',
    amount: 'ចំនួនក្នុងមួយការលក់',
    pool: (robux) => `ស្តុករួម៖ ${robux} Robux ក្នុងមួយការលក់`,
    poolHint:
      'អតិថិជនទាំងអស់របស់ LimbLox ប្រើស្តុករួមតែមួយ។ ចំនួនក្នុងស្តុកនោះមិនមែនជាចំនួនកញ្ចប់ដែលយើងអាចលក់បានទេ។',
    states: {
      unverified: 'មិនទាន់ផ្ទៀងផ្ទាត់',
      verified: 'បានផ្ទៀងផ្ទាត់',
      disabled: 'បានបិទ',
    },
    duplicate: 'មានកញ្ចប់ផ្សេងដែលដូចគ្នា',
    none: 'មិនមានកញ្ចប់តាមការស្វែងរកនេះទេ។ កញ្ចប់ដែល SKU មិនមែនជារបស់ Topix ឬ LimbLox មិនបង្ហាញនៅទីនេះទេ។',
    check: 'ពិនិត្យ',
    checkTitle: 'ពិនិត្យទំនិញរបស់អ្នកផ្គត់ផ្គង់',
    region: 'តំបន់ (បើមាន)',
    note: 'កំណត់ចំណាំ (បើមាន)',
    // By `error.code`.
    errors: {
      MAPPING_OUTDATED: 'SKU របស់កញ្ចប់នេះបានប្ដូរហើយ។ សូមបិទផ្ទាំងនេះ រួចផ្ទុកទំព័រឡើងវិញ ហើយពិនិត្យម្ដងទៀត។',
      MAPPING_NOT_FOUND: 'កញ្ចប់នេះលែងមានទំនិញរបស់អ្នកផ្គត់ផ្គង់នេះហើយ។ សូមផ្ទុកទំព័រឡើងវិញ។',
    },
  },

  pins: {
    lowStock: (values) => `ជិតអស់ស្តុក៖ ${values}`,
    left: (usd, count) => `$${usd} (នៅសល់ ${count})`,
    lowStockHint: 'បើអស់ PIN អតិថិជនទិញកាតតម្លៃនោះមិនបានទេ។',
    noPackage:
      'គ្មានកាត USD ដែលលក់ពីស្តុកទេ។ កាតជា Robux មិនត្រូវការស្តុកទេ ព្រោះប្រព័ន្ធទិញ PIN ពី Topix ពេលអតិថិជនបង់ប្រាក់រួច។ បើចង់លក់កាត USD សូមបង្កើតកញ្ចប់មួយដែលមាន SKU ដូចជា RBX-PIN-10 ជាមុនសិន។',
    available: (usd) => `កាត $${usd} នៅសល់`,
    count: (total) => `PIN ចំនួន ${total}`,
    none: 'មិនមាន PIN នៅទីនេះទេ។',
    add: 'បន្ថែម PIN',
    value: 'តម្លៃកាត',
    chooseValue: 'ជ្រើសរើសតម្លៃ',
    codes: 'PIN (មួយបន្ទាត់ដាក់មួយ)',
    encrypted: 'PIN រក្សាទុកជាសម្ងាត់ (encrypted)។ ក្រោយបន្ថែមរួច ផ្នែកគ្រប់គ្រងបង្ហាញតែ 4 តួចុងក្រោយប៉ុណ្ណោះ។',
    added: (count, usd) => `បានបន្ថែម PIN ចំនួន ${count} សម្រាប់កាត $${usd}។`,
    skipped: (count) => `រំលង ${count} ព្រោះមានរួចហើយ។`,
    valueRule: 'សូមជ្រើសរើសតម្លៃកាត។',
    linesRule: (lines) =>
      `សូមពិនិត្យបន្ទាត់ទី ${lines}។ PIN មួយមានពី 8 ដល់ 40 តួ ជាអក្សរអង់គ្លេស លេខ ឬសញ្ញា (-)។`,
    emptyRule: 'សូមបំពេញ PIN យ៉ាងតិចមួយ។',
    maxRule: (max) => `សូមបន្ថែមម្ដងយ៉ាងច្រើន ${max} PIN។`,
    valueGone: 'តម្លៃកាតនេះគ្មានកញ្ចប់ដែលកំពុងលក់ទេ។ សូមផ្ទុកទំព័រឡើងវិញ។',
    usedAt: 'ប្រើនៅ (ម៉ោងកម្ពុជា)',
    addedAt: 'បន្ថែមនៅ (ម៉ោងកម្ពុជា)',
  },
};

export default kmAdmin;
