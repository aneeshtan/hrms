<?php

namespace Database\Seeders\HrmsDemo;

/**
 * Made-up names for the demo's people, by where a person comes from, and the mix of nationalities each country's
 * offices employ. First and last names are drawn independently, so no name belongs to anyone in particular.
 */
final class Names
{
    /**
     * Name pools: male first names, female first names and family names.
     *
     * @var array<string, array{m: list<string>, f: list<string>, last: list<string>}>
     */
    public const POOLS = [
        'gulf' => [
            'm' => ['Ahmed', 'Mohammed', 'Khalid', 'Saeed', 'Rashid', 'Hamad', 'Sultan', 'Majid', 'Omar', 'Abdullah', 'Faisal', 'Yousef', 'Nasser', 'Salem', 'Turki', 'Bandar', 'Fahad', 'Mansour', 'Ibrahim', 'Saud', 'Hamdan', 'Rakan'],
            'f' => ['Fatima', 'Mariam', 'Aisha', 'Noura', 'Hessa', 'Shamma', 'Latifa', 'Reem', 'Sara', 'Maha', 'Amna', 'Alya', 'Haya', 'Lulwa', 'Dana', 'Shaikha', 'Asma', 'Nouf', 'Lama', 'Jawaher'],
            'last' => ['Al Mansoori', 'Al Hashimi', 'Al Suwaidi', 'Al Ketbi', 'Al Nuaimi', 'Al Shamsi', 'Al Mazrouei', 'Al Dhaheri', 'Al Qahtani', 'Al Ghamdi', 'Al Harbi', 'Al Zahrani', 'Al Dossary', 'Al Shehri', 'Al Mutairi', 'Al Anazi', 'Al Subaie', 'Al Rashidi', 'Al Juhani', 'Al Malki', 'Al Amri', 'Al Shammari'],
        ],
        'levant' => [
            'm' => ['Omar', 'Karim', 'Rami', 'Tarek', 'Ziad', 'Hani', 'Fadi', 'Samer', 'Bassel', 'Nabil', 'Walid', 'Jad', 'Rawad', 'Majd', 'Firas', 'Ayman', 'Mahmoud', 'Hussam'],
            'f' => ['Lina', 'Rania', 'Dima', 'Nour', 'Hala', 'Yara', 'Maya', 'Rasha', 'Joanna', 'Lara', 'Tala', 'Ruba', 'Sana', 'Farah', 'Zeina', 'Carla', 'Lama'],
            'last' => ['Haddad', 'Khoury', 'Nassar', 'Saleh', 'Mansour', 'Hamdan', 'Khalil', 'Darwish', 'Aboud', 'Shami', 'Najjar', 'Farah', 'Saba', 'Issa', 'Kassem', 'Hijazi', 'Odeh', 'Barakat', 'Zoubi', 'Tannous'],
        ],
        'egypt' => [
            'm' => ['Mohamed', 'Ahmed', 'Mostafa', 'Mahmoud', 'Amr', 'Hossam', 'Sherif', 'Karim', 'Tamer', 'Islam', 'Hany', 'Ayman', 'Wael', 'Ehab'],
            'f' => ['Nada', 'Yasmine', 'Mona', 'Dina', 'Heba', 'Rana', 'Salma', 'Nesma', 'Ghada', 'Mai', 'Aya', 'Nermine'],
            'last' => ['Hassan', 'Mahmoud', 'Ibrahim', 'Abdelrahman', 'Fawzy', 'Elsayed', 'Mostafa', 'Gamal', 'Ramadan', 'Shawky', 'Zaki', 'Fathy', 'Kamal', 'Soliman'],
        ],
        'india' => [
            'm' => ['Arjun', 'Rahul', 'Vikram', 'Rohan', 'Aditya', 'Karthik', 'Suresh', 'Ramesh', 'Anil', 'Sanjay', 'Pradeep', 'Nikhil', 'Varun', 'Abhishek', 'Manoj', 'Rajesh', 'Siddharth', 'Vivek', 'Deepak', 'Harish', 'Ravi', 'Amit', 'Gaurav', 'Naveen', 'Srinivas', 'Ajay', 'Kiran', 'Prakash'],
            'f' => ['Priya', 'Ananya', 'Divya', 'Kavya', 'Sneha', 'Pooja', 'Neha', 'Lakshmi', 'Meera', 'Deepa', 'Anjali', 'Shreya', 'Swati', 'Nisha', 'Aishwarya', 'Radhika', 'Sunita', 'Revathi', 'Shalini', 'Bhavana', 'Asha', 'Keerthi'],
            'last' => ['Sharma', 'Iyer', 'Nair', 'Menon', 'Reddy', 'Rao', 'Patel', 'Gupta', 'Kumar', 'Pillai', 'Krishnan', 'Joshi', 'Desai', 'Mehta', 'Kulkarni', 'Banerjee', 'Chatterjee', 'Verma', 'Singh', 'Agarwal', 'Shetty', 'Naidu', 'Bhat', 'Kapoor', 'Malhotra', 'Subramanian', 'Ghosh', 'Fernandes', "D'Souza", 'Thomas'],
        ],
        'pakistan' => [
            'm' => ['Usman', 'Bilal', 'Imran', 'Faisal', 'Hamza', 'Asad', 'Kamran', 'Waqas', 'Zeeshan', 'Adnan', 'Tariq', 'Shahid', 'Junaid', 'Fahad'],
            'f' => ['Ayesha', 'Sana', 'Hira', 'Mahnoor', 'Zainab', 'Saima', 'Rabia', 'Amna', 'Iqra', 'Mehwish'],
            'last' => ['Khan', 'Malik', 'Qureshi', 'Siddiqui', 'Chaudhry', 'Butt', 'Sheikh', 'Raza', 'Hussain', 'Javed', 'Iqbal', 'Mirza', 'Abbasi', 'Rana'],
        ],
        'philippines' => [
            'm' => ['Mark', 'John Paul', 'Jerome', 'Christian', 'Paolo', 'Ramon', 'Jayson', 'Carlo', 'Rommel', 'Nestor', 'Arnel', 'Ronaldo', 'Michael', 'Joel'],
            'f' => ['Maria', 'Kristine', 'Joy', 'Mary Grace', 'Jasmine', 'Rowena', 'Angelica', 'Cherry', 'Lovely', 'Rhea', 'Jennifer', 'Liza', 'Charmaine', 'Aileen'],
            'last' => ['Santos', 'Reyes', 'Cruz', 'Bautista', 'Garcia', 'Mendoza', 'Villanueva', 'Ramos', 'Aquino', 'Dela Cruz', 'Castillo', 'Navarro', 'Torres', 'Flores', 'Domingo', 'Pascual'],
        ],
        'southasia' => [
            'm' => ['Nuwan', 'Kasun', 'Chaminda', 'Ruwan', 'Bishnu', 'Ramesh', 'Suman', 'Prakash', 'Rakib', 'Shafiq', 'Anwar', 'Dilshan', 'Sagar', 'Bikash'],
            'f' => ['Dilani', 'Nadeesha', 'Sanduni', 'Anjali', 'Sita', 'Puja', 'Nasrin', 'Farzana', 'Ishara', 'Kumari'],
            'last' => ['Perera', 'Fernando', 'Silva', 'Jayasuriya', 'Wickramasinghe', 'Bandara', 'Thapa', 'Gurung', 'Shrestha', 'Tamang', 'Rahman', 'Hossain', 'Islam', 'Ahmed'],
        ],
        'africa' => [
            'm' => ['Daniel', 'Emeka', 'Chinedu', 'Tunde', 'Kwame', 'Samuel', 'Peter', 'Brian', 'Kevin', 'Joseph', 'Thabo', 'Sipho', 'David', 'Ibrahim'],
            'f' => ['Ngozi', 'Amaka', 'Funmilayo', 'Grace', 'Esther', 'Wanjiru', 'Akinyi', 'Thandiwe', 'Zanele', 'Adaeze', 'Mercy', 'Faith'],
            'last' => ['Okafor', 'Adeyemi', 'Okonkwo', 'Balogun', 'Nwosu', 'Mensah', 'Ochieng', 'Kamau', 'Mwangi', 'Otieno', 'Nkosi', 'Dlamini', 'Adebayo', 'Eze'],
        ],
        'british' => [
            'm' => ['James', 'Oliver', 'Thomas', 'William', 'Harry', 'George', 'Jack', 'Daniel', 'Matthew', 'Samuel', 'Benjamin', 'Christopher', 'Andrew', 'Richard', 'Edward', 'Michael', 'Joseph', 'Luke', 'Adam', 'Robert', 'Callum', 'Owen'],
            'f' => ['Emily', 'Charlotte', 'Sophie', 'Olivia', 'Hannah', 'Jessica', 'Lucy', 'Amelia', 'Rebecca', 'Laura', 'Katherine', 'Eleanor', 'Grace', 'Rachel', 'Sarah', 'Victoria', 'Alice', 'Megan', 'Holly', 'Fiona', 'Isla', 'Harriet'],
            'last' => ['Smith', 'Jones', 'Taylor', 'Brown', 'Wilson', 'Evans', 'Thomas', 'Roberts', 'Walker', 'Wright', 'Thompson', 'White', 'Hughes', 'Edwards', 'Green', 'Hall', 'Wood', 'Harris', 'Clarke', 'Jackson', 'Turner', 'Hill', 'Cooper', 'Ward', 'Morris', 'Bennett', 'Parker', 'Fletcher', 'Whitfield', 'Ashworth'],
        ],
        'irish' => [
            'm' => ['Sean', 'Conor', 'Cian', 'Niall', 'Darragh', 'Eoin', 'Ciaran', 'Padraig'],
            'f' => ['Aoife', 'Siobhan', 'Niamh', 'Ciara', 'Orla', 'Saoirse', 'Roisin', 'Grainne'],
            'last' => ['Murphy', 'Kelly', "O'Brien", 'Byrne', 'Ryan', "O'Connor", 'Walsh', 'Doyle', 'McCarthy', 'Gallagher'],
        ],
        'polish' => [
            'm' => ['Piotr', 'Tomasz', 'Krzysztof', 'Michal', 'Pawel', 'Marcin', 'Lukasz', 'Jakub', 'Kamil'],
            'f' => ['Anna', 'Katarzyna', 'Magdalena', 'Agnieszka', 'Joanna', 'Monika', 'Aleksandra', 'Natalia'],
            'last' => ['Nowak', 'Kowalski', 'Wisniewski', 'Wojcik', 'Kaminski', 'Lewandowski', 'Zielinski', 'Szymanski', 'Mazur', 'Krawczyk'],
        ],
        'german' => [
            'm' => ['Lukas', 'Jonas', 'Felix', 'Maximilian', 'Tobias', 'Florian', 'Sebastian', 'Stefan', 'Andreas', 'Markus', 'Thomas', 'Jan', 'Niklas', 'Matthias', 'Philipp', 'Christian', 'Dominik', 'Kai'],
            'f' => ['Anna', 'Lena', 'Laura', 'Julia', 'Katharina', 'Sophie', 'Lea', 'Hannah', 'Sarah', 'Johanna', 'Miriam', 'Sabine', 'Claudia', 'Franziska', 'Carolin', 'Stefanie', 'Nina', 'Theresa'],
            'last' => ['Muller', 'Schmidt', 'Schneider', 'Fischer', 'Weber', 'Meyer', 'Wagner', 'Becker', 'Schulz', 'Hoffmann', 'Koch', 'Richter', 'Klein', 'Wolf', 'Schroder', 'Neumann', 'Schwarz', 'Zimmermann', 'Braun', 'Kruger', 'Hartmann', 'Lange', 'Werner', 'Krause', 'Vogel', 'Brandt'],
        ],
        'turkish' => [
            'm' => ['Mehmet', 'Mustafa', 'Emre', 'Burak', 'Can', 'Kerem', 'Murat', 'Serkan', 'Volkan'],
            'f' => ['Elif', 'Zeynep', 'Ayse', 'Merve', 'Selin', 'Deniz', 'Ebru', 'Esra'],
            'last' => ['Yilmaz', 'Kaya', 'Demir', 'Sahin', 'Celik', 'Yildiz', 'Aydin', 'Ozturk', 'Arslan', 'Dogan'],
        ],
        'southeurope' => [
            'm' => ['Marco', 'Luca', 'Alessandro', 'Javier', 'Pablo', 'Diego', 'Joao', 'Tiago', 'Nikos', 'Dimitris', 'Antoine', 'Julien'],
            'f' => ['Giulia', 'Francesca', 'Chiara', 'Lucia', 'Elena', 'Carmen', 'Ines', 'Beatriz', 'Eleni', 'Sofia', 'Camille', 'Chloe'],
            'last' => ['Rossi', 'Russo', 'Ferrari', 'Bianchi', 'Romano', 'Garcia', 'Fernandez', 'Lopez', 'Martinez', 'Silva', 'Costa', 'Pereira', 'Papadopoulos', 'Georgiou', 'Dubois', 'Laurent'],
        ],
        'chinese' => [
            'm' => ['Wei Jie', 'Jun Hao', 'Zhi Hao', 'Kai Wen', 'Jia Hui', 'Ming', 'Jian', 'Hao Ran', 'Yi Xuan', 'Eugene', 'Marcus', 'Darren', 'Ryan', 'Gabriel'],
            'f' => ['Hui Min', 'Xin Yi', 'Li Ting', 'Jia Ying', 'Mei Ling', 'Shu Fen', 'Wen Qi', 'Rachel', 'Michelle', 'Cheryl', 'Joanne', 'Vanessa'],
            'last' => ['Tan', 'Lim', 'Lee', 'Ng', 'Ong', 'Wong', 'Goh', 'Chua', 'Chan', 'Koh', 'Teo', 'Ang', 'Yeo', 'Tay', 'Ho', 'Low', 'Sim', 'Chong'],
        ],
        'malay' => [
            'm' => ['Muhammad Faiz', 'Ahmad Hafiz', 'Mohd Rizal', 'Azman', 'Syafiq', 'Hakim', 'Firdaus', 'Irfan'],
            'f' => ['Nur Aisyah', 'Siti Nurhaliza', 'Farah', 'Nurul Huda', 'Aminah', 'Liyana', 'Syazwani', 'Hidayah'],
            'last' => ['Rahman', 'Ismail', 'Hassan', 'Abdullah', 'Yusof', 'Osman', 'Salleh', 'Hamid', 'Ibrahim', 'Aziz'],
        ],
        'western' => [
            'm' => ['Michael', 'David', 'Ryan', 'Jason', 'Pieter', 'Lars', 'Erik', 'Mattias', 'Liam', 'Noah', 'Ethan', 'Hugo'],
            'f' => ['Jessica', 'Ashley', 'Emma', 'Sara', 'Ingrid', 'Annika', 'Freya', 'Chloe', 'Madison', 'Sanne', 'Elise', 'Mia'],
            'last' => ['Johnson', 'Miller', 'Anderson', 'Lindqvist', 'Johansson', 'de Vries', 'Jansen', 'van Dijk', 'Peterson', 'Campbell', 'Mitchell', 'Stewart', 'Larsen', 'Nilsson'],
        ],
    ];

    /**
     * Nationalities (as EmployeeProfile::NATIONALITIES spells them) with the name pool each draws from.
     *
     * @var array<string, string>
     */
    public const POOL_OF = [
        'Emirati' => 'gulf', 'Saudi' => 'gulf', 'Omani' => 'gulf', 'Bahraini' => 'gulf',
        'Jordanian' => 'levant', 'Lebanese' => 'levant', 'Syrian' => 'levant', 'Palestinian' => 'levant',
        'Egyptian' => 'egypt', 'Sudanese' => 'egypt',
        'Indian' => 'india', 'Pakistani' => 'pakistan', 'Filipino' => 'philippines',
        'Sri Lankan' => 'southasia', 'Nepalese' => 'southasia', 'Bangladeshi' => 'southasia',
        'Nigerian' => 'africa', 'Kenyan' => 'africa', 'Ghanaian' => 'africa', 'South African' => 'africa',
        'British' => 'british', 'Irish' => 'irish', 'Polish' => 'polish', 'German' => 'german', 'Austrian' => 'german',
        'Turkish' => 'turkish', 'Italian' => 'southeurope', 'Spanish' => 'southeurope', 'Portuguese' => 'southeurope',
        'Greek' => 'southeurope', 'French' => 'southeurope', 'Singaporean' => 'chinese', 'Chinese' => 'chinese',
        'Malaysian' => 'malay', 'American' => 'western', 'Swedish' => 'western', 'Dutch' => 'western',
        'Canadian' => 'western', 'Australian' => 'western', 'Danish' => 'western',
    ];

    /**
     * The nationality mix of each country's offices, in percent. Labour-heavy teams in the Gulf lean further towards
     * South Asia (see LABOUR_MIX).
     *
     * @var array<string, array<string, int>>
     */
    public const MIX = [
        'AE' => ['Indian' => 28, 'Filipino' => 11, 'Pakistani' => 8, 'Emirati' => 6, 'Egyptian' => 7, 'Jordanian' => 5, 'Lebanese' => 5, 'Syrian' => 3, 'British' => 6, 'Sri Lankan' => 4, 'Nepalese' => 2, 'Nigerian' => 2, 'Kenyan' => 2, 'South African' => 2, 'Irish' => 1, 'Swedish' => 1, 'American' => 1, 'Palestinian' => 2, 'Bangladeshi' => 2, 'Italian' => 1, 'German' => 1],
        'SA' => ['Saudi' => 48, 'Egyptian' => 11, 'Indian' => 11, 'Pakistani' => 8, 'Filipino' => 7, 'Jordanian' => 5, 'Lebanese' => 3, 'Sudanese' => 2, 'Syrian' => 2, 'British' => 2, 'Bangladeshi' => 1],
        'GB' => ['British' => 72, 'Irish' => 4, 'Polish' => 5, 'Indian' => 6, 'Nigerian' => 3, 'Italian' => 2, 'Spanish' => 2, 'Portuguese' => 1, 'Pakistani' => 2, 'German' => 1, 'Ghanaian' => 1, 'Australian' => 1],
        'IN' => ['Indian' => 98, 'British' => 1, 'Sri Lankan' => 1],
        'SG' => ['Singaporean' => 62, 'Malaysian' => 14, 'Indian' => 9, 'Filipino' => 6, 'Chinese' => 5, 'British' => 2, 'Australian' => 2],
        'DE' => ['German' => 70, 'Turkish' => 8, 'Polish' => 5, 'Italian' => 4, 'Spanish' => 3, 'Greek' => 2, 'Austrian' => 3, 'Indian' => 3, 'French' => 1, 'Dutch' => 1],
    ];

    /** @var array<string, int> The mix of a shop-floor or site team in the Gulf. */
    public const LABOUR_MIX = ['Indian' => 34, 'Pakistani' => 16, 'Nepalese' => 14, 'Bangladeshi' => 12, 'Sri Lankan' => 8, 'Filipino' => 8, 'Egyptian' => 4, 'Kenyan' => 2, 'Sudanese' => 2];

    /** @return array{first: string, last: string} */
    public static function draw(Demo $demo, string $nationality, string $gender): array
    {
        $pool = self::POOLS[self::POOL_OF[$nationality] ?? 'western'];

        return ['first' => $demo->pick($pool[$gender === 'female' ? 'f' : 'm']), 'last' => $demo->pick($pool['last'])];
    }

    /** The part of an email address a name gives: lower case, letters only, words joined by dots. */
    public static function slug(string $name): string
    {
        $ascii = strtolower((string) preg_replace('/[^A-Za-z ]+/', '', $name));

        return (string) preg_replace('/\s+/', '.', trim($ascii));
    }
}
