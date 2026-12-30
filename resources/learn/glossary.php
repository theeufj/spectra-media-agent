<?php

return [
    [
        'ai-agent',
        'agents',
        'AI agent',
        'An AI agent is software that uses a model and a set of tools to carry out a task. Its instructions, available data and permissions shape what it can do.',
        [
            ['An example from marketing', 'Ask an agent why bookings fell last week. It could compare site visits, form starts and confirmed bookings, then point to the step where the biggest change occurred.'],
            ['What to check', 'Ask which dates and sources the agent used. If it only saw form submissions, it cannot tell you how many people actually booked.'],
        ],
    ],
    [
        'agentic-ai',
        'agents',
        'Agentic AI',
        'Agentic AI describes a system that can decide what step to take next in pursuit of a goal. The system can use results from one task to choose the next task.',
        [
            ['How it works', 'A marketing team wants to understand a fall in orders. An agent checks traffic first. If traffic looks steady, it can move on to checkout errors and payment confirmations.'],
            ['Where people set limits', 'Give the system a clear stopping point. For example, allow it to investigate and prepare a recommended change, then ask the campaign owner to approve any change to spending.'],
        ],
    ],
    [
        'answer-engine-optimisation',
        'seo',
        'Answer engine optimisation (AEO)',
        'Answer engine optimisation means writing and organising content so that a search or AI service can find a clear answer to a specific question.',
        [
            ['A useful rewrite', 'If customers ask “Can I move a booking?”, lead with your rescheduling policy. Include the deadline, any fee and the steps to request a change.'],
            ['How to judge the result', 'Check whether a customer can act on the answer without calling your team. Search services decide which answers they display, so publication alone cannot guarantee a featured answer.'],
        ],
    ],
    [
        'application-programming-interface',
        'integrations',
        'Application programming interface (API)',
        'An API is a set of rules that lets one piece of software ask another for data or request an action. Each service defines the requests it accepts.',
        [
            ['A reporting example', 'A booking system might accept a date range and return a daily count of confirmed appointments. That can be enough to compare bookings with website enquiries.'],
            ['What to ask the provider', 'Check which fields you can retrieve, how far back the records go and how many requests you can make. A figure shown on a dashboard may be missing from the API.'],
        ],
    ],
    [
        'attribution',
        'analytics',
        'Attribution',
        'Attribution is the method used to give marketing channels credit for a result, such as an enquiry, booking or sale.',
        [
            ['One order, two possible answers', 'A customer clicks a search ad on Monday and buys through an email on Friday. A first-click model credits search. A last-click model credits email.'],
            ['Avoid double counting', 'Two platforms may each claim the same sale. Start with the order count in your sales system, then compare how each platform assigned credit. Attribution alone cannot prove which activity caused the sale.'],
        ],
    ],
    [
        'attribution-window',
        'analytics',
        'Attribution window',
        'An attribution window is the period after a marketing interaction during which a platform can give that interaction credit for a later conversion.',
        [
            ['Why reports disagree', 'A customer books ten days after clicking an ad. A seven-day click window would exclude that booking. A 30-day window could include it.'],
            ['Compare like with like', 'Check whether each report counts views, clicks or both. Allow enough time for recent customers to finish buying before comparing a new campaign with an older one.'],
        ],
    ],
    [
        'brand-guidelines',
        'content',
        'Brand guidelines',
        'Brand guidelines describe how a business should look and sound across its communications. They can cover colours, logo use, tone of voice and approved wording.',
        [
            ['Give writers examples', 'If you want a friendly tone, include a customer question and a reply that sounds right for your business. Show how you would explain a delay or turn down an enquiry.'],
            ['Keep the guidance current', 'Name an owner for the guidelines and date each version. When you share a new edition with a team or an AI agent, remove superseded copies from the material they use.'],
        ],
    ],
    [
        'click-through-rate',
        'advertising',
        'Click-through rate (CTR)',
        'Click-through rate measures how often an impression leads to a click. Divide clicks by impressions and multiply by 100 to express the result as a percentage.',
        [
            ['Worked example', 'An ad appears 4,000 times and receives 80 clicks. Its click-through rate is 2%. A single person can see the ad more than once.'],
            ['When a higher rate is misleading', 'Check which clicks the report counts. A social post may attract many clicks to expand a photo while sending few visitors to your booking page.'],
        ],
    ],
    [
        'connector',
        'integrations',
        'Connector',
        'A connector is the part of an application that handles communication with another service. It can retrieve selected data, translate fields and keep records up to date.',
        [
            ['What a connection includes', 'For an analytics report, a connector may ask you to sign in, choose a property and decide which agents can use the figures. Each choice affects what appears in the report.'],
            ['When data looks wrong', 'Check the selected website, the last successful import and the dates covered. A connection can still be authorised even when its latest import failed.'],
        ],
    ],
    [
        'consent',
        'privacy',
        'Consent',
        'Consent is a person’s agreement to a specific use of their information. On a website, visitors may have separate choices for different measurement tools.',
        [
            ['Two different choices', 'A visitor might agree to traffic measurement while declining session recordings. Check that each tool follows the choice the visitor made for it.'],
            ['What that means for reports', 'A recording sample may cover fewer visits than your analytics report. Compare the groups each tool measures before interpreting a difference as a tracking fault.'],
        ],
    ],
    [
        'conversion',
        'analytics',
        'Conversion',
        'A conversion is an action your business has chosen to count as a result. It could be a completed purchase, a submitted enquiry or a confirmed appointment.',
        [
            ['Define the finish line', 'For a dental practice, a click on “Book now” shows interest. A booking confirmation means the patient secured an appointment. Give each event its own name.'],
            ['Test the count', 'Complete one test booking and refresh the confirmation page. Check whether the report shows one booking and whether the booking system agrees.'],
        ],
    ],
    [
        'conversion-funnel',
        'analytics',
        'Conversion funnel',
        'A conversion funnel is an ordered set of steps people take towards a goal. By counting how many people reach each step, you can see where they leave.',
        [
            ['Find the drop', 'Of 200 visitors, 80 start an enquiry and 60 submit it. Twenty of the 80 starters leave before submitting, a drop of 25% at that step.'],
            ['Investigate before changing the page', 'Test the form yourself and confirm that successful submissions trigger the recorded event. A missing event can look like an abandoned form.'],
        ],
    ],
    [
        'conversion-rate',
        'analytics',
        'Conversion rate',
        'Conversion rate is the percentage of a defined group that completes a goal. State whether you are counting people, visits, clicks or another unit.',
        [
            ['Worked example', 'If 12 of 300 website sessions include a completed enquiry, the session conversion rate is 4%. Each session counts once, even if someone sends two enquiries in it.'],
            ['Why the denominator matters', 'The same 12 successful sessions represent 20% of the 60 sessions in which someone started the form. Use the first rate to assess the site and the second to assess form completion.'],
        ],
    ],
    [
        'cost-per-acquisition',
        'advertising',
        'Cost per acquisition (CPA)',
        'Cost per acquisition is the average cost of achieving a defined result. In ad reports, CPA can also mean cost per action, so check which event counts.',
        [
            ['Worked example', 'A campaign spends $600 and generates 30 enquiries. That works out to $20 per enquiry. If six become paying customers, the ad cost per new customer is $100.'],
            ['Use the right cost', 'Ask which costs are included. If you are estimating the total cost of winning a customer, creative production, sales time and service fees may also matter.'],
        ],
    ],
    [
        'cost-per-click',
        'advertising',
        'Cost per click (CPC)',
        'Average cost per click is the amount spent on advertising divided by the number of clicks the report counts over the same period.',
        [
            ['Worked example', 'A campaign spends $240 on 120 clicks. Its average CPC is $2. Individual clicks may have cost more or less.'],
            ['Compare the outcome', 'A $2 click that leads to a qualified enquiry once in 20 clicks costs $40 per enquiry on average. A $1 click that leads to one in 100 costs $100 per enquiry.'],
        ],
    ],
    [
        'creative-brief',
        'content',
        'Creative brief',
        'A creative brief is a short set of instructions for producing an ad, article or social post. It describes the audience, the message and the action you want people to take.',
        [
            ['What a useful brief says', 'For a new workshop, specify who it suits, the confirmed date, the booking deadline and where to send readers. Include the approved price and any conditions that must appear beside it.'],
            ['Make review easier', 'List claims that need evidence, words to avoid and who can sign off. Ask the reviewer to compare the final copy and image with the same brief.'],
        ],
    ],
    [
        'customer-relationship-management',
        'integrations',
        'Customer relationship management (CRM)',
        'Customer relationship management is the practice of tracking interactions with prospects and customers. A CRM system stores records such as contacts, companies and sales opportunities.',
        [
            ['How it helps marketing', 'A website report might show 40 enquiries. Your sales team can use its CRM to see how many qualified, how many received quotes and how many eventually bought.'],
            ['Choose the right record', 'One company can have several contacts and several potential deals. Count deals when assessing sales opportunities and customers when assessing how many businesses bought.'],
        ],
    ],
    [
        'data-freshness',
        'analytics',
        'Data freshness',
        'Data freshness describes how current the information in a report is. The report creation time, last successful import and latest complete day can all differ.',
        [
            ['A common timing gap', 'A report generated on Wednesday might include sales through Monday because Tuesday’s figures are still processing. A newer report could contain exactly the same sales data.'],
            ['Before comparing totals', 'Find the latest complete day shared by both sources and compare the same period in the same time zone. Treat a missing day as unknown until you can confirm a zero.'],
        ],
    ],
    [
        'generative-engine-optimisation',
        'seo',
        'Generative engine optimisation (GEO)',
        'Generative engine optimisation describes efforts to make business information easy for AI systems to find, interpret and reference when they generate an answer.',
        [
            ['Make a claim easy to check', 'For a delivery service, publish the areas served, cut-off times, exclusions and the date you checked them. Keep those details consistent across your ordering page and FAQs.'],
            ['Measure with care', 'Track the questions you tested, the dates and any sources cited. Generated answers can vary between people and over time. A single mention is weak evidence of a lasting change in visibility.'],
        ],
    ],
    [
        'hosted-service',
        'hosting',
        'Hosted service',
        'A hosted service runs on infrastructure managed for you by a provider. Your team typically uses the service through a browser or a connected application.',
        [
            ['What to clarify', 'Ask who operates the service, installs updates, backs up data and responds to incidents. Confirm which responsibilities remain with your team, such as managing user access.'],
            ['Compare with running it yourself', 'If your business needs the software in its own cloud account, agree who will handle deployment, monitoring, upgrades and recovery before comparing quotes.'],
        ],
    ],
    [
        'human-in-the-loop',
        'agents',
        'Human in the loop',
        'A human in the loop is a person who reviews or decides part of an otherwise automated process. The team defines which steps need review and who can approve them.',
        [
            ['Where to put the review', 'A creative agent can prepare a draft. A marketing lead then checks the wording, image, destination and audience before deciding whether it is ready for publication.'],
            ['Keep the decision specific', 'Record the version covered by the approval. If someone changes the offer or swaps the image, ask the reviewer to check the revised version.'],
        ],
    ],
    [
        'mcp-server',
        'mcp',
        'MCP server',
        'An MCP server is a program that makes tools or information available to compatible AI applications through the Model Context Protocol.',
        [
            ['What the server does', 'When you ask an AI app for the latest report, the app can call a tool on the server. The server checks access and returns the permitted report for the selected business.'],
            ['Decide what to expose', 'For a weekly reporting task, a tool that reads the latest saved report may be enough. Starting an investigation or changing a campaign would require a different capability.'],
        ],
    ],
    [
        'mcp-ui',
        'mcp',
        'MCP-UI',
        'MCP-UI refers to interactive interfaces delivered through the Model Context Protocol. A compatible AI app can display a preview or controls alongside a tool’s text response.',
        [
            ['An example from Creative Studio', 'A marketing team reviewing a draft can use an inline preview to check the image and its accompanying copy in the conversation. The team can then decide what needs revising.'],
            ['If you only see text', 'Support for interactive panels varies by app. Check whether your app supports MCP Apps and look for the draft in the shared review workspace before requesting a second copy.'],
        ],
    ],
    [
        'model-context-protocol',
        'mcp',
        'Model Context Protocol (MCP)',
        'The Model Context Protocol is a shared standard that lets AI applications discover and use tools and information provided by other software.',
        [
            ['A question you can ask', 'With a reporting connection in place, try “Which dates does the latest report cover, and what changed?” The AI app can request the saved report through MCP and use it to answer.'],
            ['What determines access', 'The available tools and the permissions granted to the connection determine what the app can do. Reading a saved report and running new work are separate capabilities.'],
        ],
    ],
    [
        'oauth',
        'privacy',
        'OAuth',
        'OAuth lets you authorise one application to access selected resources in another service. You sign in with the service that holds the data and review the requested permissions.',
        [
            ['What to check during sign-in', 'Check the account, the app requesting access and each permission. Selecting the correct account is especially important when you manage several businesses.'],
            ['Check the scope of access', 'A provider may group several capabilities under one permission. Read the provider’s wording and compare it with your team’s requirements before agreeing.'],
        ],
    ],
    [
        'pilot',
        'commercial',
        'Pilot',
        'A pilot is a limited trial of a service with a defined goal, a timeframe and a decision to make at the end.',
        [
            ['Choose one repeatable task', 'For example, trial a weekly marketing report for one business. Record how long the team currently spends preparing it and which numbers the manager checks.'],
            ['Agree what success means', 'Measure preparation time, corrections and review time over the trial. At the end, compare the figures with the original process and decide whether to expand, adjust or stop.'],
        ],
    ],
    [
        'qualified-lead',
        'commercial',
        'Qualified lead',
        'A qualified lead is an enquiry that meets criteria your business has agreed are worth pursuing. Those criteria vary with the product, customer and sales process.',
        [
            ['An example for a service business', 'A local installer might qualify an enquiry once the customer is in the service area, needs a supported product and wants installation within three months.'],
            ['Keep the comparison fair', 'Agree the criteria with sales and record the reason when an enquiry falls outside them. If the criteria change, mark the date so the next report can explain a change in lead quality.'],
        ],
    ],
    [
        'retrieval-augmented-generation',
        'agents',
        'Retrieval-augmented generation (RAG)',
        'Retrieval-augmented generation is a way to give an AI model relevant material at the time it answers a question. A search step selects passages from a collection of sources.',
        [
            ['When it helps', 'A business with a large product catalogue can retrieve the warranty terms for a specific model before drafting a reply. The model receives the selected passages alongside the question.'],
            ['Where it can go wrong', 'Similar product names or superseded documents can lead to the wrong passage being selected. Check the product code, source date and exact wording before quoting a warranty.'],
        ],
    ],
    [
        'return-on-ad-spend',
        'advertising',
        'Return on ad spend (ROAS)',
        'Return on ad spend measures the revenue credited to advertising for each dollar spent on ads. Divide attributed revenue by ad spend for the same period.',
        [
            ['Worked example', 'An ad campaign costs $500 and receives credit for $2,000 in sales. Its ROAS is 4 times spend, also written as 400%.'],
            ['Check the margin', 'If those sales have a 20% gross margin, they contribute $400 before advertising. After the $500 ad cost, the campaign is $100 short of covering that cost. Check refunds and how sales were attributed too.'],
        ],
    ],
    [
        'search-engine-optimisation',
        'seo',
        'Search engine optimisation (SEO)',
        'Search engine optimisation is the work of helping search engines find and understand your pages so people can discover relevant information through unpaid search results.',
        [
            ['Start with a customer question', 'If customers search for the lead time on a service, make the answer easy to find on the service page. Give the page a descriptive title and link to it from the relevant category.'],
            ['Check the outcome', 'Compare how often the page appeared in search, how many people clicked and whether visitors completed the intended action. Seasonal demand and changes in search results can also affect those numbers.'],
        ],
    ],
];
